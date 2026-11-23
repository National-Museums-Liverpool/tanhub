<?php

namespace App\Commands;

use App\Commands\Support\UsesImportLock;
use App\Models\ImportOffsetModel;
use App\Services\Import\Adapter\OccurrenceSourceAdapterFactory;
use App\Services\Import\Persistence\OccurrenceImportService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Revisit Atlas records without running the normal occurrence importer. */
class BackfillNbnAttribution extends BaseCommand
{
    use UsesImportLock;

    protected $group = 'tanhub';
    protected $name = 'import:nbn-attribution';
    protected $description = 'Backfill NBN Atlas attribution for existing occurrences.';
    protected $usage = 'import:nbn-attribution [options]';
    protected $options = [
        '--group' => 'Configured geography key; required when there is more than one.',
        '--pages' => 'Maximum pages per invocation (default 10).',
        '--page-size' => 'Records per page, at least 2 (default from Import config).',
        '--dry-run' => 'Count matches without writing attribution or checkpoints.',
        '--restart' => 'Replay the selected backfill stream from the beginning.',
    ];

    /**
     * Replay one stream under the import lock, saving progress after each successful page.
     *
     * @param array<int|string, mixed> $params Spark command parameters.
     * @return int CLI exit status.
     */
    public function run(array $params): int
    {
        $config = $this->loadImportConfig();
        if ($config === null) {
            return EXIT_ERROR;
        }

        try {
            $group = $params['group'] ?? CLI::getOption('group')
                ?? (count($config->geographicRegions) === 1 ? array_key_first($config->geographicRegions) : null);
            if (! is_string($group) || ! isset($config->geographicRegions[$group])) {
                throw new InvalidArgumentException('Choose a configured --group: ' . implode(', ', array_keys($config->geographicRegions)));
            }
            $pages = filter_var($params['pages'] ?? CLI::getOption('pages') ?? 10, FILTER_VALIDATE_INT);
            $size = filter_var($params['page-size'] ?? CLI::getOption('page-size') ?? $config->defaultPageSize, FILTER_VALIDATE_INT);
            if ($pages === false || $pages < 1 || $size === false || $size < 2) {
                throw new InvalidArgumentException('Use a positive --pages and a --page-size of at least 2.');
            }
            $dryRun = array_key_exists('dry-run', $params) || (bool) CLI::getOption('dry-run');
            $restart = array_key_exists('restart', $params) || (bool) CLI::getOption('restart');

            $ran = $this->runWithImportLock(function () use ($config, $group, $pages, $size, $dryRun, $restart): void {
                $adapter = (new OccurrenceSourceAdapterFactory($config))->make('nbn', $group);
                $writer = new OccurrenceImportService();
                $offsets = model(ImportOffsetModel::class);
                $key = 'nbn-attribution:' . $group;
                if (! $restart && $offsets->isComplete($key)) {
                    CLI::write("Backfill for {$group} is already complete. Use --restart to replay it.");
                    return;
                }
                $checkpoint = $restart ? '0' : ($offsets->getCheckpoint($key) ?? '0');
                if ($restart && ! $dryRun) {
                    $offsets->invalidateWithCheckpoint($key, $checkpoint);
                }
                $complete = false;
                $totals = ['matched' => 0, 'missed' => 0, 'updated' => 0];
                for ($i = 0; $i < $pages && ! $complete; $i++) {
                    $page = $adapter->fetchPage($checkpoint, $size);
                    $next = $page->records === [] ? $checkpoint : ($page->nextCheckpoint ?? $checkpoint);
                    if ($page->hasMore && $next === $checkpoint) {
                        throw new RuntimeException("Atlas did not advance the backfill cursor for {$group}.");
                    }
                    $result = $writer->replayAtlasAttribution($page->records, $dryRun);
                    foreach ($result as $field => $count) {
                        $totals[$field] += $count;
                    }
                    $complete = ! $page->hasMore;
                    $checkpoint = $next;
                    if (! $dryRun) {
                        $offsets->setCheckpoint($key, $checkpoint);
                        if ($complete) {
                            $offsets->setCompletion($key, true);
                        }
                    }
                }
                CLI::write(sprintf(
                    '%s%s: %d matched, %d missed, %d occurrence links/licences updated. %s at %s.',
                    $dryRun ? 'DRY RUN ' : '',
                    $group,
                    $totals['matched'],
                    $totals['missed'],
                    $totals['updated'],
                    $complete ? 'Complete' : 'Resume',
                    $checkpoint,
                ));
            });
            return $ran ? EXIT_SUCCESS : EXIT_ERROR;
        } catch (Throwable $exception) {
            CLI::error($exception->getMessage());
            return EXIT_ERROR;
        }
    }
}
