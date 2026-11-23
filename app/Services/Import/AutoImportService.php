<?php

namespace App\Services\Import;

use App\Models\ImportOffsetModel;
use App\Models\ImportRunModel;
use App\Services\Stats\StatsDirtyScopeService;
use Config\Import as ImportConfig;
use DateTimeInterface;
use RuntimeException;

/**
 * Selects and executes the next automated import task.
 *
 * Used by the scheduled/CLI "auto" import entry point (see
 * {@see \App\Commands\ImportAuto}) to decide, without an operator picking a
 * task manually, which single import to run next: queued admin requests, incomplete taxonomy
 * bootstrap tasks, then runnable prerequisites for unfinished report tasks,
 * then scheduled report/derived work and occurrence imports according to the
 * configured cadence.
 * Delegates execution to {@see \App\Services\Import\EntityImportOrchestrator}
 * (via the `importOrchestrator` service), {@see \App\Services\Import\ImportOrchestrator}
 * (via `occurrenceImportOrchestrator`), or {@see DerivedImportRunner} depending
 * on the selected task's kind.
 */
class AutoImportService
{
    /**
     * Ordered taxonomy entity import source keys that must all be complete
     * before any report/occurrence task is considered. Order matters: the
     * first incomplete entry is selected next, so this also encodes the
     * dependency order between taxonomy entities (e.g. `taxa` after its
     * lookup tables, `taxon_names` after `taxa`).
     *
     * @var array<int, string>
     */
    private const BOOTSTRAP_TASKS = [
        'indicia-taxonomy:recording_schemes',
        'indicia-taxonomy:geographic_regions',
        'indicia-taxonomy:grid_square_stats',
        'indicia-taxonomy:taxon_groups',
        'indicia-taxonomy:taxon_ranks',
        'indicia-taxonomy:taxa',
        'indicia-taxonomy:taxon_names',
    ];

    /**
     * Derived/report statistics tasks considered for automated runs, each
     * naming its tracking `source_key` and the CodeIgniter service name that
     * implements it. Selection picks whichever of these has gone longest
     * without a successful run (see {@see self::leastRecentlySuccessful()}).
     *
     * @var array<int, array<string, string>>
     */
    private const REPORT_TASKS = [
        ['source_key' => 'derived-stats:grid_square_stats_counts', 'service' => 'gridSquareStatsCountsService'],
        ['source_key' => 'derived-stats:taxon_rarity', 'service' => 'taxonRarityService'],
        ['source_key' => 'derived-stats:taxon_year_stats', 'service' => 'taxonYearStatsService'],
        ['source_key' => 'derived-stats:taxon_stats', 'service' => 'taxonStatsService'],
    ];

    /**
     * Report tasks whose unfinished work can be delayed by their prerequisites.
     *
     * @var array<int, string>
     */
    private const DEPENDENCY_CHAIN_TASKS = [
        'derived-stats:taxon_stats',
        'derived-stats:grid_square_stats_counts',
        'derived-stats:taxon_rarity',
    ];

    /**
     * Occurrence import source keys eligible for automated runs once all
     * bootstrap taxonomy tasks are complete. Selection picks whichever
     * source was least recently run successfully.
     *
     * @var array<int, string>
     */
    private const OCCURRENCE_TASKS = [
        'indicia-occurrences:occurrences',
        'nbn-occurrences:occurrences',
    ];

    /**
     * Create the automated import service.
     *
     * All dependencies are optional constructor-promoted properties resolved
     * lazily from the container when null, which keeps this service easy to
     * unit test with fakes/mocks while defaulting to the real CodeIgniter
     * services/models in production.
     *
     * @param ImportOffsetModel|null   $importOffsetModel   Completion state model.
     * @param ImportRunModel|null      $importRunModel       Run history model.
     * @param DerivedImportRunner|null $derivedImportRunner Derived task runner.
    * @param StatsDirtyScopeService|null $statsDirtyScopeService Dirty stats queue service.
     */
    public function __construct(
        private readonly ?ImportOffsetModel $importOffsetModel = null,
        private readonly ?ImportRunModel $importRunModel = null,
        private readonly ?DerivedImportRunner $derivedImportRunner = null,
        private readonly ?StatsDirtyScopeService $statsDirtyScopeService = null,
        private readonly ?ImportTaskDependencyService $taskDependencyService = null,
    ) {
    }

    /**
     * Select the next task according to the automation rules.
     *
     * Priority order: queued admin work and its prerequisites, then the first
     * not-yet-complete taxonomy bootstrap task,
     * in the fixed order of {@see self::BOOTSTRAP_TASKS}; (2) the least-recently
     * successful runnable task in a dependency chain for unfinished report
     * work; (3) a due report/derived task; (4) an incomplete occurrence source;
     * (5) otherwise, the least-recently-run occurrence source. A derived task
     * that has never succeeded is considered due immediately.
     *
     * @param DateTimeInterface|null $now Reserved clock override for selection.
     * @return array<string, mixed> Selected task metadata. Always includes
     *                              `source_key`, `kind` (`entity`|`derived`|`occurrence`),
     *                              and `reason` (human-readable explanation of why
     *                              this task was selected). `kind`-specific keys:
     *                              `source`/`entity` for `entity`, `service` for
     *                              `derived`, `source` for `occurrence`. `derived`
     *                              and `occurrence` selections also include `last_run`
     *                              (ISO timestamp string or null).
     */
    public function select(?DateTimeInterface $now = null): array
    {
        $queued = $this->selectQueued();
        if ($queued !== null) {
            return $queued;
        }

        $offsetModel = $this->importOffsetModel ?? model(ImportOffsetModel::class);

        foreach (self::BOOTSTRAP_TASKS as $sourceKey) {
            if (! $offsetModel->isComplete($sourceKey)) {
                return [
                    'source_key' => $sourceKey,
                    'kind' => 'entity',
                    'source' => 'indicia',
                    'entity' => substr($sourceKey, strlen('indicia-taxonomy:')),
                    'reason' => 'required import is not complete',
                ];
            }
        }

        $dirtyScopeService = $this->statsDirtyScopeService ?? service('statsDirtyScopeService');
        $blockingTask = $this->selectBlockingTask($offsetModel, $dirtyScopeService);
        if ($blockingTask !== null) {
            return $blockingTask;
        }

        $reportTasks = array_values(array_filter(self::REPORT_TASKS, function (array $task) use ($offsetModel, $dirtyScopeService): bool {
            if ($task['source_key'] === 'derived-stats:taxon_year_stats') {
                return $this->statsTaskHasWork($offsetModel, $dirtyScopeService, $task['source_key'], StatsDirtyScopeService::TAXON_YEAR);
            }
            if ($task['source_key'] === 'derived-stats:taxon_stats') {
                return $this->statsTaskHasWork($offsetModel, $dirtyScopeService, $task['source_key'], StatsDirtyScopeService::TAXON);
            }

            return true;
        }));
        $reportSelection = $this->leastRecentlySuccessful($reportTasks);
        $config = config(ImportConfig::class);
        $incompleteOccurrenceTasks = array_values(array_filter(
            self::OCCURRENCE_TASKS,
            static fn (string $sourceKey): bool => ! $offsetModel->isComplete($sourceKey),
        ));

        $occurrenceRunsPerDerivedRun = $incompleteOccurrenceTasks === []
            ? (int) $config->occurrenceRunsPerDerivedRun
            : (int) $config->incompleteOccurrenceRunsPerDerivedRun;
        $occurrenceRunsPerDerivedRun = max(1, $occurrenceRunsPerDerivedRun);
        $successfulOccurrenceRuns = $this->successfulOccurrenceRunsSinceLastDerived();
        $derivedTaskDue = $reportSelection['last_run'] === null
            || $successfulOccurrenceRuns >= $occurrenceRunsPerDerivedRun;

        if ($incompleteOccurrenceTasks !== [] && ! $derivedTaskDue) {
            $occurrenceSelection = $this->leastRecentlySuccessful($incompleteOccurrenceTasks);

            return [
                'source_key' => $occurrenceSelection['task'],
                'kind' => 'occurrence',
                'source' => str_starts_with($occurrenceSelection['task'], 'nbn-') ? 'nbn' : 'indicia',
                'reason' => 'occurrence source is incomplete',
                'last_run' => $occurrenceSelection['last_run'],
            ];
        }

        if ($derivedTaskDue) {
            return [
                'source_key' => $reportSelection['task']['source_key'],
                'kind' => 'derived',
                'service' => $reportSelection['task']['service'],
                'reason' => $reportSelection['last_run'] === null
                    ? 'report statistics task has never run successfully'
                    : 'configured number of occurrence runs since the last derived run',
                'last_run' => $reportSelection['last_run'],
            ];
        }

        $occurrenceSelection = $this->leastRecentlySuccessful(self::OCCURRENCE_TASKS);

        return [
            'source_key' => $occurrenceSelection['task'],
            'kind' => 'occurrence',
            'source' => str_starts_with($occurrenceSelection['task'], 'nbn-') ? 'nbn' : 'indicia',
            'reason' => 'occurrence source was least recently run',
            'last_run' => $occurrenceSelection['last_run'],
        ];
    }

    /**
     * Determine whether a stats task needs initial, incomplete, or dirty work.
     *
     * @param ImportOffsetModel       $offsetModel Import completion model.
     * @param StatsDirtyScopeService  $dirtyScopeService Dirty queue service.
     * @param string                  $sourceKey Stats task source key.
     * @param string                  $statType Queue statistic type.
     * @return bool True when the task should be considered by automation.
     */
    private function statsTaskHasWork(
        ImportOffsetModel $offsetModel,
        StatsDirtyScopeService $dirtyScopeService,
        string $sourceKey,
        string $statType,
    ): bool {
        $dependencyService = $this->taskDependencyService ?? service('importTaskDependencyService');
        return $dependencyService->isRunnable($sourceKey)
            && $this->statsTaskNeedsWork($offsetModel, $dirtyScopeService, $sourceKey, $statType);
    }

    /**
     * Determine whether a derived statistics task has incomplete or dirty work.
     *
     * @param ImportOffsetModel      $offsetModel Completion state model.
     * @param StatsDirtyScopeService $dirtyScopeService Dirty statistics queue service.
     * @param string                 $sourceKey Task source key.
     * @param string                 $statType Queue statistic type.
     * @return bool True when the task needs a run.
     */
    private function statsTaskNeedsWork(
        ImportOffsetModel $offsetModel,
        StatsDirtyScopeService $dirtyScopeService,
        string $sourceKey,
        string $statType,
    ): bool {
        if ($offsetModel->hasSourceKey($sourceKey)) {
            return ! $offsetModel->isComplete($sourceKey)
                || $dirtyScopeService->hasWork($statType);
        }

        $runModel = $this->importRunModel ?? model(ImportRunModel::class);
        $run = $runModel
            ->where('source_key', $sourceKey)
            ->where('status', 'success')
            ->orderBy('finished_at', 'desc')
            ->first();

        if ($run === null) {
            return true;
        }

        return $dirtyScopeService->hasWork($statType);
    }

    /**
     * Select the oldest runnable prerequisite for unfinished report work.
     *
     * Traverses dependencies from report tasks that need work. If a task has
     * unfinished prerequisites, only its deepest unfinished prerequisites are
     * candidates; otherwise the task itself is ready to run. This keeps work
     * that blocks report completion ahead of unrelated scheduled maintenance.
     *
     * @param ImportOffsetModel      $offsetModel Completion state model.
     * @param StatsDirtyScopeService $dirtyScopeService Dirty statistics queue service.
     * @return array<string, mixed>|null Selected task metadata, or null when no
     *                                    unfinished dependency chain exists.
     */
    private function selectBlockingTask(
        ImportOffsetModel $offsetModel,
        StatsDirtyScopeService $dirtyScopeService,
    ): ?array {
        $dependencyService = $this->taskDependencyService ?? service('importTaskDependencyService');
        $candidates = [];

        foreach (self::DEPENDENCY_CHAIN_TASKS as $sourceKey) {
            if (! $this->taskNeedsWork($sourceKey, $offsetModel, $dirtyScopeService)) {
                continue;
            }

            $candidates = array_merge(
                $candidates,
                $this->runnableDependencyLeaves($sourceKey, $offsetModel, $dirtyScopeService),
            );
        }

        $candidates = array_values(array_unique($candidates));
        if ($candidates === []) {
            return null;
        }

        $selection = $this->leastRecentlySuccessful($candidates);
        $sourceKey = (string) $selection['task'];
        $task = $this->taskMetadata($sourceKey);
        $task['reason'] = 'task has not been completed yet so it has priority';
        $task['last_run'] = $selection['last_run'];

        return $task;
    }

    /**
     * Return the deepest unfinished tasks on a report task's dependency paths.
     *
     * @param string                 $sourceKey Task to inspect.
     * @param ImportOffsetModel      $offsetModel Completion state model.
     * @param StatsDirtyScopeService $dirtyScopeService Dirty statistics queue service.
     * @return array<int, string> Runnable unfinished task source keys.
     */
    private function runnableDependencyLeaves(
        string $sourceKey,
        ImportOffsetModel $offsetModel,
        StatsDirtyScopeService $dirtyScopeService,
    ): array {
        $dependencyService = $this->taskDependencyService ?? service('importTaskDependencyService');
        $unfinishedDependencies = array_values(array_filter(
            $dependencyService->dependenciesOf($sourceKey),
            fn (string $dependency): bool => $this->taskNeedsWork(
                $dependency,
                $offsetModel,
                $dirtyScopeService,
            ),
        ));

        if ($unfinishedDependencies === []) {
            return [$sourceKey];
        }

        $leaves = [];
        foreach ($unfinishedDependencies as $dependency) {
            $leaves = array_merge(
                $leaves,
                $this->runnableDependencyLeaves($dependency, $offsetModel, $dirtyScopeService),
            );
        }

        return $leaves;
    }

    /**
     * Determine whether a dependency task has incomplete work.
     *
     * @param string                 $sourceKey Task source key.
     * @param ImportOffsetModel      $offsetModel Completion state model.
     * @param StatsDirtyScopeService $dirtyScopeService Dirty statistics queue service.
     * @return bool True when the task is incomplete or has queued work.
     */
    private function taskNeedsWork(
        string $sourceKey,
        ImportOffsetModel $offsetModel,
        StatsDirtyScopeService $dirtyScopeService,
    ): bool {
        if ($sourceKey === 'derived-stats:taxon_year_stats') {
            return $this->statsTaskNeedsWork(
                $offsetModel,
                $dirtyScopeService,
                $sourceKey,
                StatsDirtyScopeService::TAXON_YEAR,
            );
        }

        if ($sourceKey === 'derived-stats:taxon_stats') {
            return $this->statsTaskNeedsWork(
                $offsetModel,
                $dirtyScopeService,
                $sourceKey,
                StatsDirtyScopeService::TAXON,
            );
        }

        return ! $offsetModel->isComplete($sourceKey);
    }

    /**
     * Build task metadata for a dependency-chain selection.
     *
     * @param string $sourceKey Task source key.
     * @return array<string, mixed> Task metadata understood by {@see self::run()}.
     *
     * @throws RuntimeException If the dependency graph references an unregistered task.
     */
    private function taskMetadata(string $sourceKey): array
    {
        foreach (self::BOOTSTRAP_TASKS as $bootstrapTask) {
            if ($sourceKey === $bootstrapTask) {
                return [
                    'source_key' => $sourceKey,
                    'kind' => 'entity',
                    'source' => 'indicia',
                    'entity' => substr($sourceKey, strlen('indicia-taxonomy:')),
                ];
            }
        }

        foreach (self::OCCURRENCE_TASKS as $occurrenceTask) {
            if ($sourceKey === $occurrenceTask) {
                return [
                    'source_key' => $sourceKey,
                    'kind' => 'occurrence',
                    'source' => str_starts_with($sourceKey, 'nbn-') ? 'nbn' : 'indicia',
                ];
            }
        }

        foreach (self::REPORT_TASKS as $reportTask) {
            if ($sourceKey === $reportTask['source_key']) {
                return [
                    'source_key' => $sourceKey,
                    'kind' => 'derived',
                    'service' => $reportTask['service'],
                ];
            }
        }

        throw new RuntimeException('Dependency graph references an unregistered import task.');
    }

    /**
     * Select a queued admin request or a prerequisite while holding the import lock.
     *
     * @return array<string, mixed>|null Runnable queued work with execution metadata.
     */
    public function selectQueued(): ?array
    {
        $queued = service('importTaskQueueService')->select();

        return $queued === null ? null : array_merge($this->taskMetadata($queued['source_key']), $queued);
    }

    /**
     * Select and execute one automated import task.
     *
     * Resolves `limit`/`pageSize` to at least 1, falling back to the
     * configured defaults ({@see \Config\Import::$defaultLimit},
     * {@see \Config\Import::$defaultLimit::$defaultPageSize}) when zero/falsy
     * values are passed. Selects a task via {@see self::select()} unless one
     * is supplied, then dispatches to the orchestrator/runner matching the
     * task's `kind`.
     *
     * @param int                       $limit        Maximum records for the selected import.
     * @param int                       $pageSize     Occurrence page size.
     * @param bool                      $dryRun       Whether persistence is disabled.
     * @param array<string,mixed>|null  $selectedTask Previously selected task metadata
     *                                                (as returned by {@see self::select()});
     *                                                when null, a task is selected internally.
     * @param float|null $occurrencePageDeadline Monotonic deadline in seconds for UI occurrence paging.
     *
     * @return array<string, mixed> Result with `task` (the selected task metadata)
     *                              and `result` (the orchestrator/runner's result array,
     *                              whose shape depends on the task kind; see
     *                              {@see \App\Services\Import\EntityImportOrchestrator::run()},
     *                              {@see \App\Services\Import\ImportOrchestrator::run()}, and
     *                              {@see DerivedImportRunner::run()}).
     *
     * @throws RuntimeException When the selected task's `kind` is not runnable.
     */
    public function run(
        int $limit,
        int $pageSize,
        bool $dryRun = false,
        ?array $selectedTask = null,
        ?float $occurrencePageDeadline = null,
    ): array
    {
        $task = $selectedTask ?? $this->select();
        $config = config(ImportConfig::class);
        $limit = max(1, $limit ?: (int) $config->defaultLimit);
        $pageSize = max(1, $pageSize ?: (int) $config->defaultPageSize);

        if (isset($task['queue_id'])) {
            $result = service('importTaskQueueService')->run(
                $task,
                fn (callable $onRunCreated): array => $this->execute(
                    $task, $limit, $pageSize, $dryRun, $onRunCreated, $occurrencePageDeadline,
                ),
                $dryRun,
            );
        } else {
            service('importTaskQueueService')->assertRunnable($task['source_key']);
            $result = $this->execute($task, $limit, $pageSize, $dryRun, null, $occurrencePageDeadline);
        }

        return ['task' => $task, 'result' => $result];
    }

    /**
     * Dispatch one batch to its existing import runner.
     *
     * @param array<string, mixed> $task Execution metadata.
     * @param int $limit Record limit.
     * @param int $pageSize Occurrence page size.
     * @param bool $dryRun Whether data writes are disabled.
     * @param callable(int): void|null $onRunCreated Run linkage callback.
     * @param float|null $occurrencePageDeadline Monotonic deadline in seconds for UI occurrence paging.
     * @return array<string, mixed> Batch result.
     */
    private function execute(
        array $task,
        int $limit,
        int $pageSize,
        bool $dryRun,
        ?callable $onRunCreated = null,
        ?float $occurrencePageDeadline = null,
    ): array
    {
        if ($task['kind'] === 'entity') {
            $result = service('importOrchestrator')->run('indicia', $task['entity'], $limit, $dryRun, null, $onRunCreated);
        } elseif ($task['kind'] === 'occurrence') {
            $result = service('occurrenceImportOrchestrator')->run(
                $task['source'], $limit, $pageSize, $dryRun, null, $onRunCreated, $occurrencePageDeadline,
            );
        } elseif ($task['kind'] === 'derived') {
            $runner = $this->derivedImportRunner ?? service('derivedImportRunner');
            $result = $runner->run($task['source_key'], $task['service'], $dryRun, $onRunCreated);
        } else {
            throw new RuntimeException('Selected import task is not runnable.');
        }

        return $result;
    }

    /**
     * Find the least recently successful task in a deterministic list.
     *
     * Iterates the given task list in order, looking up each task's most
     * recent `success` run in {@see ImportRunModel}. A task that has never
     * succeeded (`last_run === null`) is treated as more stale than any task
     * with a recorded successful run, so it is preferred; ties are broken by
     * list order (the first entry wins unless a strictly earlier one is found).
     *
     * @param array<int, array<string, string>|string> $tasks Task definitions: either
     *                                                        a `source_key`/`service` map
     *                                                        (report tasks) or a bare
     *                                                        source key string (occurrence tasks).
     *
     * @return array{task: array<string, string>|string, last_run: string|null} The
     *         least-recently-successful task and its last successful run timestamp
     *         (null if it has never succeeded).
     */
    private function leastRecentlySuccessful(array $tasks): array
    {
        $runModel = $this->importRunModel ?? model(ImportRunModel::class);
        $selectedTask = $tasks[0];
        $selectedLastRun = null;

        foreach ($tasks as $index => $task) {
            $sourceKey = is_array($task) ? $task['source_key'] : $task;
            $row = $runModel
                ->where('source_key', $sourceKey)
                ->where('status', 'success')
                ->orderBy('finished_at', 'desc')
                ->first();
            $lastRun = is_array($row) && is_scalar($row['finished_at'] ?? null)
                ? (string) $row['finished_at']
                : null;

            if ($index === 0) {
                $selectedLastRun = $lastRun;
                continue;
            }

            if ($index > 0 && ($selectedLastRun !== null && ($lastRun === null || $lastRun < $selectedLastRun))) {
                $selectedTask = $task;
                $selectedLastRun = $lastRun;
            }
        }

        return ['task' => $selectedTask, 'last_run' => $selectedLastRun];
    }

    /**
     * Count successful occurrence runs since the most recent successful derived run.
     *
     * @return int Number of successful occurrence runs in the current fairness window.
     */
    private function successfulOccurrenceRunsSinceLastDerived(): int
    {
        $runModel = $this->importRunModel ?? model(ImportRunModel::class);
        $lastDerivedRun = $runModel
            ->whereIn('source_key', array_column(self::REPORT_TASKS, 'source_key'))
            ->where('status', 'success')
            ->orderBy('finished_at', 'desc')
            ->first();

        if (! is_array($lastDerivedRun) || ! is_scalar($lastDerivedRun['finished_at'] ?? null)) {
            return 0;
        }

        return (int) $runModel
            ->whereIn('source_key', self::OCCURRENCE_TASKS)
            ->where('status', 'success')
            ->where('finished_at >', (string) $lastDerivedRun['finished_at'])
            ->countAllResults();
    }
}