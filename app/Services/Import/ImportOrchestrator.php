<?php

namespace App\Services\Import;

use App\Models\DataSourceModel;
use App\Models\ImportOffsetModel;
use App\Models\ImportRunModel;
use App\Services\Import\Adapter\OccurrenceSourceAdapterFactory;
use App\Services\Import\Persistence\GeographicRegionsOccurrenceImportService;
use App\Services\Import\Persistence\OccurrenceImportService;
use App\Services\Stats\StatsDirtyScopeService;
use Config\Import as ImportConfig;
use InvalidArgumentException;
use RuntimeException;

/**
 * Orchestrates adapter fetch, persistence, and checkpoint tracking.
 *
 * Drives a full occurrence import run for one source (`indicia` or `nbn`):
 * pages through {@see \App\Services\Import\Adapter\OccurrenceSourceAdapterInterface}
 * (created by {@see \App\Services\Import\Adapter\OccurrenceSourceAdapterFactory}),
 * persists each page via {@see \App\Services\Import\Persistence\OccurrenceImportService},
 * re-assigns geographic regions for each persisted page via
 * {@see \App\Services\Import\Persistence\GeographicRegionsOccurrenceImportService}
 * and advances the source's checkpoint/completion state in
 * {@see \App\Models\ImportOffsetModel}. This is the occurrence-import
 * counterpart to {@see \App\Services\Import\EntityImportOrchestrator}, which
 * handles taxonomy entity imports.
 */
class ImportOrchestrator
{
    /**
     * Initialize occurrence import orchestration dependencies.
     *
     * @param ImportConfig|null                   $config Import configuration.
     * @param OccurrenceSourceAdapterFactory|null $adapterFactory Source adapter factory.
     * @param OccurrenceImportService|null        $occurrenceImportService Occurrence persistence service.
     * @param ImportRunModel|null                 $importRunModel Import run tracker model.
     * @param DataSourceModel|null                $dataSourceModel Data source model.
     * @param ImportOffsetModel|null              $importOffsetModel Import offset/checkpoint model.
    * @param GeographicRegionsOccurrenceImportService|null $geographicRegionsOccurrenceImportService Geographic assignment service.
        * @param StatsDirtyScopeService|null             $statsDirtyScopeService Dirty statistics queue service.
     * @param \Closure(): float|null $clock Monotonic clock in seconds; defaults to hrtime.
     */
    public function __construct(
        private readonly ?ImportConfig $config = null,
        private readonly ?OccurrenceSourceAdapterFactory $adapterFactory = null,
        private readonly ?OccurrenceImportService $occurrenceImportService = null,
        private readonly ?ImportRunModel $importRunModel = null,
        private readonly ?DataSourceModel $dataSourceModel = null,
        private readonly ?ImportOffsetModel $importOffsetModel = null,
        private readonly ?GeographicRegionsOccurrenceImportService $geographicRegionsOccurrenceImportService = null,
        private readonly ?StatsDirtyScopeService $statsDirtyScopeService = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * Execute an occurrence import run for a source.
     *
     * Resolves a starting checkpoint (an explicit override, else the last
     * successful checkpoint, else `'0'` for a brand-new `nbn` source), then
     * repeatedly fetches and persists pages of up to `$pageSize` records
     * until either `$limit` records have been processed, the adapter reports
     * no more pages, a page returns zero records, a row error occurs, or the next
     * page is predicted to exceed the optional web deadline.
     * After each page, geographic memberships for that page's changed occurrences
     * are rebuilt immediately. The checkpoint advances to the persistence service's
     * reported `last_checkpoint` (falling back to the adapter's
     * `nextCheckpoint`), so a failed run can resume from the last
     * successfully-persisted record rather than re-fetching everything.
     *
     * A row error during persistence stops paging immediately (`break`) and
     * leaves the checkpoint at the last value where an error was reported by
     * the persistence layer, so the next run retries from there rather than
     * skipping the failed records. On success, and only when not `$dryRun`,
     * {@see \App\Services\Import\Persistence\GeographicRegionsOccurrenceImportService}
     * assigns geographic regions to changed occurrences after each page;
     * any errors from that step are folded into the run's total
     * error count and can flip the run to `failed`.
     *
     * NBN processes one configured geography group per bounded invocation.
     * Each group has an independent cursor; the public task completes only
     * when all groups finish. Indicia retains one combined stream. Progress
     * comes only from import_offsets, so clearing offsets restarts population.
     *
     * @param string      $sourceKey Source key to import from (`indicia` or `nbn`).
     * @param int         $limit Maximum records to process in this run.
     * @param int         $pageSize Source page size per fetch.
     * @param bool        $dryRun Whether persistence and checkpoint/completion
     *                            updates are disabled for this run.
     * @param string|null $checkpointOverride Optional checkpoint to resume from instead
     *                                        of the last successful checkpoint.
     * @param callable(int): void|null $onRunCreated Callback linking a new run to its queue request.
     * @param float|null $pageDeadline Monotonic deadline in seconds, supplied by the web runner only.
     *
     * @return array<string, int|string|bool|null> Result with `run_id`, `status`
     *         (`success`|`failed`), `checkpoint` (final checkpoint reached),
     *         `fetched`, `inserted`, `updated`, `skipped`, and `errors`
     *         (totals across all pages processed in this run), plus `geography_group`
     *         for the selected NBN stream (null for Indicia), and `stopped_for_time_budget`.
     *
     * @throws InvalidArgumentException When no `data_sources` row exists for the
     *                                  source's configured abbreviation.
     * @throws RuntimeException         When any taxonomy dependency is incomplete, or
     *                                  when a page fetch/persist step throws (the
     *                                  original exception is wrapped and the run is
     *                                  marked failed before rethrowing).
     */
    public function run(
        string $sourceKey,
        int $limit,
        int $pageSize,
        bool $dryRun = false,
        ?string $checkpointOverride = null,
        ?callable $onRunCreated = null,
        ?float $pageDeadline = null,
    ): array {
        $config = $this->config ?? config(ImportConfig::class);
        $adapterFactory = $this->adapterFactory ?? new OccurrenceSourceAdapterFactory($config);
        $occurrenceImportService = $this->occurrenceImportService ?? new OccurrenceImportService();
        $importRunModel = $this->importRunModel ?? model(ImportRunModel::class);
        $dataSourceModel = $this->dataSourceModel ?? model(DataSourceModel::class);
        $importOffsetModel = $this->importOffsetModel ?? model(ImportOffsetModel::class);

        $geographicRegionsOccurrenceImportService = null;

        if (! $dryRun) {
            $geographicRegionsOccurrenceImportService = $this->geographicRegionsOccurrenceImportService
                ?? service('geographicRegionsOccurrenceImportService');
        }

        $source = strtolower($sourceKey);
        $sourceEntityKey = $this->occurrenceSourceKey($source);
        $progress = null;
        $group = null;
        $progressKey = $sourceEntityKey;
        if ($source === 'nbn') {
            if ($checkpointOverride !== null && count($config->geographicRegions) > 1) {
                throw new InvalidArgumentException('A checkpoint override is ambiguous with multiple geography groups. Clear import offsets to restart population.');
            }
            $progress = new GeographicImportProgress($importOffsetModel, $sourceEntityKey, array_keys($config->geographicRegions));
        }

        $this->assertTaxonomyDependenciesComplete($importOffsetModel);
        if ($progress !== null) {
            $group = $progress->select();
            $progressKey = $progress->key($group);
        }

        $sourceAbbr = strtoupper($adapterFactory->sourceAbbr($source));

        $dataSource = $dataSourceModel->where('abbr', $sourceAbbr)->first();

        if ($dataSource === null) {
            throw new InvalidArgumentException('No data_sources row found for abbr: ' . $sourceAbbr);
        }

        $checkpoint = $checkpointOverride
            ?? $importOffsetModel->getCheckpoint($progressKey)
            ?? ($source === 'nbn' ? '0' : null);

        $runId = (int) $importRunModel->insert([
            'source_key' => $sourceEntityKey,
            'source_abbr' => $sourceAbbr,
            'status' => 'running',
            'checkpoint' => $checkpoint,
            'started_at' => date('Y-m-d H:i:s'),
        ]);

        $total = [
            'fetched' => 0,
            'inserted' => 0,
            'updated' => 0,
            'skipped' => 0,
            'errors' => 0,
        ];

        $processed = 0;
        $hasMore = true;
        $geographicRegionAssignmentFailed = false;
        $stoppedForTimeBudget = false;
        $longestPage = 0.0;
        $clock = $this->clock ?? static fn (): float => hrtime(true) / 1e9;

        try {
            $adapter = $adapterFactory->make($source, $group);
            if ($onRunCreated !== null) {
                $onRunCreated($runId);
            }
            while ($hasMore && $processed < $limit) {
                if ($pageDeadline !== null) {
                    $pageStarted = $clock();
                    // Always attempt one page so repeated UI batches can make progress.
                    if ($longestPage > 0 && $pageStarted + $longestPage >= $pageDeadline) {
                        $stoppedForTimeBudget = true;
                        break;
                    }
                }
                $batchLimit = min($pageSize, $limit - $processed);
                $page = $adapter->fetchPage($checkpoint, $batchLimit);

                $counts = $occurrenceImportService->import(
                    $page->records,
                    (int) $dataSource['id'],
                    $sourceAbbr,
                    $dryRun,
                );

                $total['fetched'] += $counts['fetched'];
                $total['inserted'] += $counts['inserted'];
                $total['updated'] += $counts['updated'];
                $total['skipped'] += $counts['skipped'];
                $total['errors'] += $counts['errors'];

                $changedOccurrences = (array) ($counts['changed_occurrences'] ?? []);
                if ($changedOccurrences !== [] && ! $dryRun) {
                    ($this->statsDirtyScopeService ?? service('statsDirtyScopeService'))
                        ->enqueueOccurrenceChanges($changedOccurrences);
                }

                if ($counts['errors'] === 0 && ! $dryRun) {
                    $assignmentResult = $geographicRegionsOccurrenceImportService->run(
                        false,
                        (array) ($counts['changed_occurrence_ids'] ?? []),
                    );

                    if ($changedOccurrences !== []) {
                        ($this->statsDirtyScopeService ?? service('statsDirtyScopeService'))
                            ->enqueueCurrentOccurrenceScopes((array) ($counts['changed_occurrence_ids'] ?? []));
                    }

                    if (((int) ($assignmentResult['errors'] ?? 0)) > 0) {
                        $total['errors'] += (int) ($assignmentResult['errors'] ?? 0);
                        $geographicRegionAssignmentFailed = true;
                    }
                }

                $processed += (int) ($counts['processed'] ?? 0);
                $checkpoint = $counts['errors'] > 0
                    ? ($counts['last_checkpoint'] ?? $checkpoint)
                    : ($counts['last_checkpoint'] ?? $page->nextCheckpoint ?? $checkpoint);
                $hasMore = $counts['errors'] > 0 ? true : ($page->hasMore && $counts['fetched'] > 0);

                if ($counts['fetched'] === 0) {
                    $hasMore = false;
                    break;
                }

                if ($counts['errors'] > 0 || $geographicRegionAssignmentFailed) {
                    break;
                }

                if ($pageDeadline !== null) {
                    $longestPage = max($longestPage, $clock() - $pageStarted);
                }
            }

            $status = $total['errors'] > 0 ? 'failed' : 'success';

            if (! $dryRun) {
                if (! $geographicRegionAssignmentFailed) {
                    $importOffsetModel->setCheckpoint($progressKey, $checkpoint);
                }

                $complete = $status === 'success' && $hasMore === false;
                if ($progress !== null) {
                    $progress->finish($group, $complete);
                } else {
                    $importOffsetModel->setCompletion($sourceEntityKey, $complete);
                }
            }

            $importRunModel->update($runId, [
                'status' => $status,
                'checkpoint' => $checkpoint,
                'fetched_count' => $total['fetched'],
                'inserted_count' => $total['inserted'],
                'updated_count' => $total['updated'],
                'skipped_count' => $total['skipped'],
                'error_count' => $total['errors'],
                'message' => ($group !== null ? 'Geography group: ' . $group . '. ' : '')
                    . ($dryRun ? 'Dry-run execution.' : ($total['errors'] > 0 ? 'Import stopped on first row error. Re-run to continue from the last successful checkpoint.' : 'Batch completed.'))
                    . ($stoppedForTimeBudget ? ' Paused before the next page to stay within the web request time limit.' : ''),
                'finished_at' => date('Y-m-d H:i:s'),
            ]);

            return [
                'run_id' => $runId,
                'status' => $status,
                'geography_group' => $group,
                'checkpoint' => $checkpoint,
                'fetched' => $total['fetched'],
                'inserted' => $total['inserted'],
                'updated' => $total['updated'],
                'skipped' => $total['skipped'],
                'errors' => $total['errors'],
                'stopped_for_time_budget' => $stoppedForTimeBudget,
            ];
        } catch (\Throwable $exception) {
            if (! $dryRun) {
                $importOffsetModel->setCheckpoint($progressKey, $checkpoint);
                if ($progress !== null) {
                    $progress->finish($group, false);
                } else {
                    $importOffsetModel->setCompletion($sourceEntityKey, false);
                }
            }

            $importRunModel->update($runId, [
                'status' => 'failed',
                'checkpoint' => $checkpoint,
                'fetched_count' => $total['fetched'],
                'inserted_count' => $total['inserted'],
                'updated_count' => $total['updated'],
                'skipped_count' => $total['skipped'],
                'error_count' => $total['errors'] + 1,
                'message' => ($group !== null ? 'Geography group: ' . $group . '. ' : '') . $exception->getMessage(),
                'finished_at' => date('Y-m-d H:i:s'),
            ]);

            throw new RuntimeException('Import failed: ' . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Build the occurrence source key used for run and checkpoint tracking.
     *
     * @param string $source Source key.
     *
     * @return string Canonical occurrence source/entity key.
     */
    private function occurrenceSourceKey(string $source): string
    {
        return $source . '-occurrences:occurrences';
    }

    /**
     * Ensure taxonomy prerequisites are complete before importing occurrences.
     *
     * Occurrence records reference taxa, recording schemes, and geographic
     * regions, so all taxonomy entities must be fully imported first. The
     * taxonomy source key is derived from the first configured entry in
     * `Config\Import::$taxonomySources`, defaulting to `indicia`.
     *
     * @param ImportOffsetModel $importOffsetModel Import offset/checkpoint model.
     *
     * @return void
     *
     * @throws RuntimeException When one or more taxonomy entities are incomplete.
     */
    private function assertTaxonomyDependenciesComplete(ImportOffsetModel $importOffsetModel): void
    {
        $taxonomySource = strtolower((string) array_key_first((array) ($this->config?->taxonomySources ?? config(ImportConfig::class)->taxonomySources)));

        if ($taxonomySource === '') {
            $taxonomySource = 'indicia';
        }

        $requiredEntities = [
            'recording_schemes',
            'geographic_regions',
            'grid_square_stats',
            'taxon_groups',
            'taxon_ranks',
            'taxa',
            'taxon_names',
        ];

        $missing = [];

        foreach ($requiredEntities as $entity) {
            $sourceKey = $taxonomySource . '-taxonomy:' . $entity;

            if (! $importOffsetModel->isComplete($sourceKey)) {
                $missing[] = $entity;
            }
        }

        if ($missing === []) {
            return;
        }

        throw new RuntimeException(
            'Cannot import occurrences until these imports are complete: ' . implode(', ', $missing),
        );
    }
}
