<?php

namespace Tests;

use App\Services\Import\EntityImportOrchestrator;
use App\Services\Import\ImportLock;
use App\Services\Import\ImportOrchestrator;
use App\Services\Stats\GridSquareStatsCountsService;
use App\Services\Stats\TaxonRarityService;
use App\Services\Stats\TaxonStatsService;
use Config\Auth;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Shield\Test\AuthenticationTesting;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * @internal
 */
final class ImportsPageTest extends CIUnitTestCase
{
    use FeatureTestTrait;
    use AuthenticationTesting;

    protected function setUp(): void
    {
        parent::setUp();

        \Config\Services::reset();
        $_SESSION = [];
        $_COOKIE = [];
        $this->withSession([]);

        if (function_exists('auth')) {
            try {
                auth()->logout();
            } catch (\Throwable) {
            }
        }

        config(Auth::class)->actions['register'] = null;

        $migrate = service('migrations');
        $migrate->setNamespace(null);
        $migrate->latest();

        $this->seedImportOffsets();
    }

    public function testImportsPageRequiresLogin(): void
    {
        $result = $this->get('imports');

        $result->assertStatus(302);
        $result->assertRedirect();
    }

    public function testImportsPageShowsBlockedDependenciesForManager(): void
    {
        $this->authenticateAs('imports-manager@example.com', 'manager');

        $result = $this->get('imports');

        $result->assertStatus(200);
        $result->assertSee('Imports');
        $result->assertSee('Blocked by taxon_groups');
        $result->assertSee('Restart');
        $result->assertSee('grid_square_stats_counts');
        $result->assertSee('taxon_rarity');
        $result->assertDontSee('Not implemented');
    }

    /**
     * Retain blocked requests and advance their prerequisites instead of discarding them.
     */
    public function testRunBlockedTaskAdvancesPrerequisite(): void
    {
        $this->authenticateAs('imports-admin-blocked@example.com', 'admin');
        $mock = $this->createMock(EntityImportOrchestrator::class);
        $mock->expects($this->once())->method('run')
            ->with('indicia', 'taxon_groups', $this->greaterThan(0), false, null)
            ->willReturn(['status' => 'success', 'has_more' => true]);
        \Config\Services::injectMock('importOrchestrator', $mock);

        $result = $this->post('imports/run', [
            'source_key' => 'indicia-taxonomy:taxa',
        ]);

        $result->assertStatus(302);
        $result->assertRedirectTo(site_url('imports'));
        $result->assertSessionHas('message');

        $queueRows = db_connect()
            ->table('import_task_queue')
            ->where('source_key', 'indicia-taxonomy:taxa')
            ->get()
            ->getResultArray();

        $this->assertCount(1, $queueRows);
        $this->assertSame('queued', $queueRows[0]['status']);
    }

    public function testResetOccurrenceTaskStartsFromBeginning(): void
    {
        $this->authenticateAs('imports-admin-reset@example.com', 'admin');

        $db = db_connect();
        $db->table('import_offsets')
            ->where('source_key', 'indicia-occurrences:occurrences')
            ->update([
                'next_offset' => 123,
                'next_checkpoint' => '405840078',
                'is_complete' => 1,
            ]);

        $result = $this->post('imports/reset', [
            'source_key' => 'indicia-occurrences:occurrences',
        ] + $this->csrfFields());

        $result->assertStatus(302);
        $result->assertRedirectTo(site_url('imports'));
        $result->assertSessionHas('message');

        $row = $db->table('import_offsets')
            ->where('source_key', 'indicia-occurrences:occurrences')
            ->get()
            ->getRowArray();

        $this->assertIsArray($row);
        $this->assertSame('0', (string) $row['next_checkpoint']);
        $this->assertSame(0, (int) $row['next_offset']);
        $this->assertSame(0, (int) $row['is_complete']);
    }

    /**
     * Restart every configured geography child without resetting unrelated tasks.
     */
    public function testResetGroupedTasksClearsAllChildProgress(): void
    {
        $this->authenticateAs('imports-admin-groups@example.com', 'admin');
        $config = config(\Config\Import::class);
        $original = $config->geographicRegions;
        $config->geographicRegions['lrc'] = [
            'indiciaLocationType' => 'LRC Boundary', 'nbnField' => 'cl1012',
            'locations' => [['irecordName' => 'Lancashire Environmental Records Network']],
        ];
        $offsets = model(\App\Models\ImportOffsetModel::class);
        try {
            foreach (['indicia-taxonomy:geographic_regions', 'indicia-taxonomy:grid_square_stats', 'nbn-occurrences:occurrences'] as $parent) {
                foreach (array_keys($config->geographicRegions) as $group) {
                    $offsets->setOffset($parent . ':' . $group, 50);
                    $offsets->setCheckpoint($parent . ':' . $group, 'old-cursor');
                    $offsets->setCompletion($parent . ':' . $group, true);
                }
                $offsets->setCompletion($parent, true);
                $response = $this->post('imports/reset', ['source_key' => $parent] + $this->csrfFields());
                $response->assertRedirectTo(site_url('imports'));
                $this->assertFalse($offsets->isComplete($parent));
                foreach (array_keys($config->geographicRegions) as $group) {
                    $key = $parent . ':' . $group;
                    $this->assertSame(0, $offsets->getOffset($key));
                    $this->assertFalse($offsets->isComplete($key));
                    $this->assertSame(str_starts_with($parent, 'nbn-') ? '0' : null, $offsets->getCheckpoint($key));
                }
            }
            $this->assertSame('abc123', $offsets->getCheckpoint('indicia-occurrences:occurrences'));
        } finally {
            $config->geographicRegions = $original;
        }
    }

    public function testResetQueuedTaskShowsErrorWithoutChangingProgress(): void
    {
        $this->authenticateAs('imports-admin-reset-queued@example.com', 'admin');

        $db = db_connect();
        $db->table('import_task_queue')->insert([
            'source_key' => 'indicia-occurrences:occurrences',
            'status' => 'queued',
            'queued_at' => date('Y-m-d H:i:s'),
        ]);

        $result = $this->post('imports/reset', [
            'source_key' => 'indicia-occurrences:occurrences',
        ] + $this->csrfFields());

        $result->assertStatus(302);
        $result->assertRedirectTo(site_url('imports'));
        $result->assertSessionHas('error');

        $row = $db->table('import_offsets')
            ->where('source_key', 'indicia-occurrences:occurrences')
            ->get()
            ->getRowArray();

        $this->assertIsArray($row);
        $this->assertSame('abc123', (string) $row['next_checkpoint']);
    }

    public function testRunUnblockedTaskQueuesAndRuns(): void
    {
        $this->markTaxonomyDependenciesComplete();

        $this->authenticateAs('imports-admin-run@example.com', 'admin');

        $mock = $this->createMock(EntityImportOrchestrator::class);
        $mock->expects($this->once())
            ->method('run')
            ->with('indicia', 'taxon_names', $this->greaterThan(0), false, null)
            ->willReturn([
                'status' => 'success',
                'run_id' => 99,
            ]);

        \Config\Services::injectMock('importOrchestrator', $mock);

        $result = $this->post('imports/run', [
            'source_key' => 'indicia-taxonomy:taxon_names',
        ]);

        $result->assertStatus(302);
        $result->assertRedirectTo(site_url('imports'));
        $result->assertSessionHas('message');

        $queueRow = db_connect()
            ->table('import_task_queue')
            ->where('source_key', 'indicia-taxonomy:taxon_names')
            ->orderBy('id', 'desc')
            ->get()
            ->getRowArray();

        $this->assertNull($queueRow);
    }

    /**
     * Keep an admin task queued when another import owns the exclusive lock.
     *
     * @return void
     */
    public function testRunTaskRemainsQueuedWhenAnotherImportIsRunning(): void
    {
        $this->markTaxonomyDependenciesComplete();
        $this->authenticateAs('imports-admin-lock@example.com', 'admin');

        $lock = $this->createMock(ImportLock::class);
        $lock->expects($this->once())->method('acquire')->willReturn(false);
        $lock->expects($this->never())->method('release');
        \Config\Services::injectMock('importLock', $lock);

        $orchestrator = $this->createMock(EntityImportOrchestrator::class);
        $orchestrator->expects($this->never())->method('run');
        \Config\Services::injectMock('importOrchestrator', $orchestrator);

        $result = $this->post('imports/run', [
            'source_key' => 'indicia-taxonomy:taxon_names',
        ]);

        $result->assertStatus(302);
        $result->assertRedirectTo(site_url('imports'));
        $result->assertSessionHas('message');

        $queueRow = db_connect()
            ->table('import_task_queue')
            ->where('source_key', 'indicia-taxonomy:taxon_names')
            ->get()
            ->getRowArray();

        $this->assertIsArray($queueRow);
        $this->assertSame('queued', $queueRow['status']);
    }

    public function testRunNbnOccurrenceTaskQueuesAndRuns(): void
    {
        $this->markTaxonomyDependenciesComplete();

        $mock = $this->createMock(ImportOrchestrator::class);
        $mock->expects($this->once())
            ->method('run')
            ->with(
                'nbn', $this->greaterThan(0), $this->greaterThan(0), false, null,
                $this->callback('is_callable'), $this->isType('float'),
            )
            ->willReturn([
                'status' => 'success',
                'has_more' => false,
                'run_id' => 102,
                'fetched' => 10,
                'inserted' => 8,
                'updated' => 1,
                'skipped' => 1,
                'errors' => 0,
            ]);

        \Config\Services::injectMock('occurrenceImportOrchestrator', $mock);

        $this->authenticateAs('imports-admin-nbn@example.com', 'admin');

        $result = $this->post('imports/run', [
            'source_key' => 'nbn-occurrences:occurrences',
        ]);

        $result->assertStatus(302);
        $result->assertRedirectTo(site_url('imports'));
        $result->assertSessionHas('warning');

        $queueRow = db_connect()
            ->table('import_task_queue')
            ->where('source_key', 'nbn-occurrences:occurrences')
            ->orderBy('id', 'desc')
            ->get()
            ->getRowArray();

        $this->assertNull($queueRow);
    }

    /**
     * Recover interrupted work under the lock and require explicit retry.
     */
    public function testRunRecoversStaleRunningOccurrenceTask(): void
    {
        $this->markTaxonomyDependenciesComplete();

        $db = db_connect();
        $runId = $db->table('import_runs')->insert([
            'source_key' => 'indicia-occurrences:occurrences',
            'source_abbr' => 'IREC',
            'status' => 'running',
            'checkpoint' => 'tracking-123',
            'started_at' => date('Y-m-d H:i:s', time() - 7200),
        ], true);
        $db->table('import_task_queue')->insert([
            'source_key' => 'indicia-occurrences:occurrences',
            'run_id' => $runId,
            'status' => 'running',
            'started_at' => date('Y-m-d H:i:s', time() - 7200),
        ]);

        $mock = $this->createMock(ImportOrchestrator::class);
        $mock->expects($this->never())->method('run');

        \Config\Services::injectMock('occurrenceImportOrchestrator', $mock);

        $this->authenticateAs('imports-admin-recovery@example.com', 'admin');

        $result = $this->post('imports/run', [
            'source_key' => 'indicia-occurrences:occurrences',
        ]);

        $result->assertStatus(302);
        $result->assertRedirectTo(site_url('imports'));
        $result->assertSessionHas('warning');

        $staleRun = $db->table('import_runs')->where('id', $runId)->get()->getRowArray();
        $this->assertIsArray($staleRun);
        $this->assertSame('failed', (string) $staleRun['status']);

        $staleQueue = $db->table('import_task_queue')->where('run_id', $runId)->get()->getRowArray();
        $this->assertIsArray($staleQueue);
        $this->assertSame('failed', (string) $staleQueue['status']);
    }

    public function testRunTaskWithSkippedRecordsShowsWarning(): void
    {
        $this->markTaxonomyDependenciesComplete();

        $this->authenticateAs('imports-admin-warning@example.com', 'admin');

        $mock = $this->createMock(EntityImportOrchestrator::class);
        $mock->expects($this->once())
            ->method('run')
            ->with('indicia', 'taxon_names', $this->greaterThan(0), false, null)
            ->willReturn([
                'status' => 'success',
                'run_id' => 100,
                'fetched' => 10,
                'inserted' => 8,
                'updated' => 0,
                'skipped' => 2,
                'errors' => 0,
            ]);

        \Config\Services::injectMock('importOrchestrator', $mock);

        $result = $this->post('imports/run', [
            'source_key' => 'indicia-taxonomy:taxon_names',
        ]);

        $result->assertStatus(302);
        $result->assertRedirectTo(site_url('imports'));
        $result->assertSessionHas('warning');

        $queueRow = db_connect()
            ->table('import_task_queue')
            ->where('source_key', 'indicia-taxonomy:taxon_names')
            ->orderBy('id', 'desc')
            ->get()
            ->getRowArray();

        $this->assertNull($queueRow);
    }

    public function testRunTaskWithErrorsShowsErrorSummaryAndMarksQueueFailed(): void
    {
        $this->markTaxonomyDependenciesComplete();

        $this->authenticateAs('imports-admin-error@example.com', 'admin');

        $mock = $this->createMock(EntityImportOrchestrator::class);
        $mock->expects($this->once())
            ->method('run')
            ->with('indicia', 'taxon_names', $this->greaterThan(0), false, null)
            ->willReturn([
                'status' => 'failed',
                'run_id' => 101,
                'fetched' => 10,
                'inserted' => 7,
                'updated' => 0,
                'skipped' => 1,
                'errors' => 2,
            ]);

        \Config\Services::injectMock('importOrchestrator', $mock);

        $result = $this->post('imports/run', [
            'source_key' => 'indicia-taxonomy:taxon_names',
        ]);

        $result->assertStatus(302);
        $result->assertRedirectTo(site_url('imports'));
        $result->assertSessionHas('error');

        $queueRow = db_connect()
            ->table('import_task_queue')
            ->where('source_key', 'indicia-taxonomy:taxon_names')
            ->orderBy('id', 'desc')
            ->get()
            ->getRowArray();

        $this->assertIsArray($queueRow);
        $this->assertSame('failed', $queueRow['status']);
    }

    /**
     * Expose manual queue controls without changing state when the page is refreshed.
     */
    public function testQueuePageIsReadOnlyAndShowsManualControls(): void
    {
        $this->authenticateAs('imports-admin-readonly@example.com', 'admin');
        $db = db_connect();
        $db->table('import_task_queue')->insert([
            'source_key' => 'derived-stats:taxon_stats',
            'status' => 'queued',
            'queued_at' => '2026-10-14 14:51:22',
        ]);
        $db->table('import_task_queue')->insert([
            'source_key' => 'indicia-taxonomy:taxon_groups',
            'status' => 'running',
            'started_at' => '2026-10-14 14:00:00',
        ]);
        $before = $db->table('import_task_queue')->orderBy('id')->get()->getResultArray();
        $lock = $this->createMock(ImportLock::class);
        $lock->expects($this->never())->method('acquire');
        \Config\Services::injectMock('importLock', $lock);

        $result = $this->get('imports');

        $result->assertStatus(200);
        $result->assertSee('Process next batch now');
        $result->assertSee('Remove from queue');
        $result->assertSee('2026-10-14 14:51:22');
        $result->assertSee('Run');
        $this->assertSame($before, $db->table('import_task_queue')->orderBy('id')->get()->getResultArray());
    }

    /**
     * Process an existing request without enqueueing a second unrelated task.
     */
    public function testProcessExistingQueueWithoutAddingTask(): void
    {
        $this->markTaxonomyDependenciesComplete();
        $this->authenticateAs('imports-admin-process@example.com', 'admin');
        service('importTaskQueueService')->enqueue('indicia-taxonomy:taxon_names');
        $mock = $this->createMock(EntityImportOrchestrator::class);
        $mock->expects($this->once())->method('run')
            ->willReturn(['status' => 'success', 'has_more' => false]);
        \Config\Services::injectMock('importOrchestrator', $mock);

        $result = $this->post('imports/process', $this->csrfFields());

        $result->assertRedirectTo(site_url('imports'));
        $result->assertSessionHas('message');
        $this->assertSame(0, db_connect()->table('import_task_queue')->countAllResults());
    }

    /**
     * Keep a manual request bounded to one batch rather than draining other requests.
     */
    public function testManualProcessingRunsOnlyOneQueuedBatch(): void
    {
        $this->markTaxonomyDependenciesComplete();
        $this->authenticateAs('imports-admin-bounded@example.com', 'admin');
        $queue = service('importTaskQueueService');
        $queue->enqueue('indicia-taxonomy:taxon_names');
        $queue->enqueue('indicia-taxonomy:recording_schemes');
        $mock = $this->createMock(EntityImportOrchestrator::class);
        $mock->expects($this->once())->method('run')
            ->with('indicia', 'taxon_names', $this->greaterThan(0), false, null, $this->callback('is_callable'))
            ->willReturn(['status' => 'success', 'has_more' => false]);
        \Config\Services::injectMock('importOrchestrator', $mock);

        $result = $this->post('imports/process', $this->csrfFields());

        $result->assertSessionHas('message');
        $rows = $queue->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('indicia-taxonomy:recording_schemes', $rows[0]['source_key']);
    }

    /**
     * Offer explicit retry and removal without changing import checkpoints.
     */
    public function testRetryAndRemoveQueueRequests(): void
    {
        $this->authenticateAs('imports-admin-retry@example.com', 'admin');
        $db = db_connect();
        $db->table('import_task_queue')->insert([
            'source_key' => 'indicia-occurrences:occurrences',
            'status' => 'failed',
        ]);
        $id = $db->insertID();
        $result = $this->get('imports');
        $result->assertSee('Retry');
        $result->assertSee('The last attempt failed or was interrupted.');

        $result = $this->post('imports/queue', [
            'queue_id' => $id, 'action' => 'retry',
        ] + $this->csrfFields());
        $result->assertSessionHas('message');
        $this->assertSame('queued', $db->table('import_task_queue')->where('id', $id)->get()->getRowArray()['status']);

        $result = $this->post('imports/queue', [
            'queue_id' => $id, 'action' => 'remove',
        ] + $this->csrfFields());
        $result->assertSessionHas('message');
        $this->assertSame(0, $db->table('import_task_queue')->countAllResults());
        $this->assertSame('abc123', model(\App\Models\ImportOffsetModel::class)->getCheckpoint('indicia-occurrences:occurrences'));
    }

    /**
     * Busy manual processing leaves both waiting and running requests untouched.
     */
    public function testBusyProcessDoesNotRecoverOrConsumeQueue(): void
    {
        $this->authenticateAs('imports-admin-busy@example.com', 'admin');
        $db = db_connect();
        $db->table('import_task_queue')->insert([
            'source_key' => 'derived-stats:taxon_stats', 'status' => 'running',
            'started_at' => '2026-10-14 14:00:00',
        ]);
        $lock = $this->createMock(ImportLock::class);
        $lock->expects($this->once())->method('acquire')->willReturn(false);
        $lock->expects($this->never())->method('release');
        \Config\Services::injectMock('importLock', $lock);

        $result = $this->post('imports/process', $this->csrfFields());

        $result->assertSessionHas('message');
        $this->assertSame('running', $db->table('import_task_queue')->get()->getRowArray()['status']);
    }

    public function testRunDerivedGridSquareStatsCountsTask(): void
    {
        $this->markTaxonomyDependenciesComplete();

        $db = db_connect();
        $db->table('import_offsets')->where('source_key', 'indicia-occurrences:occurrences')->update(['is_complete' => 1]);
        $db->table('import_offsets')->insert([
            'source_key' => 'nbn-occurrences:occurrences',
            'next_offset' => 0,
            'next_checkpoint' => null,
            'is_complete' => 1,
        ]);

        $this->authenticateAs('imports-admin-derived@example.com', 'admin');

        $mock = $this->createMock(GridSquareStatsCountsService::class);
        $mock->expects($this->once())
            ->method('run')
            ->with(false)
            ->willReturn([
                'status' => 'success',
                'fetched' => 5,
                'inserted' => 0,
                'updated' => 3,
                'skipped' => 0,
                'errors' => 0,
            ]);

        \Config\Services::injectMock('gridSquareStatsCountsService', $mock);

        $result = $this->post('imports/run', [
            'source_key' => 'derived-stats:grid_square_stats_counts',
        ]);

        $result->assertStatus(302);
        $result->assertRedirectTo(site_url('imports'));
        $result->assertSessionHas('message');

        $queueRow = $db->table('import_task_queue')
            ->where('source_key', 'derived-stats:grid_square_stats_counts')
            ->orderBy('id', 'desc')
            ->get()
            ->getRowArray();

        $this->assertNull($queueRow);

        $runRow = $db->table('import_runs')
            ->where('source_key', 'derived-stats:grid_square_stats_counts')
            ->orderBy('id', 'desc')
            ->get()
            ->getRowArray();

        $this->assertIsArray($runRow);
        $this->assertSame('success', (string) $runRow['status']);
        $this->assertSame(5, (int) $runRow['fetched_count']);
        $this->assertSame(3, (int) $runRow['updated_count']);
    }

    public function testRunDerivedTaxonRarityTask(): void
    {
        $this->markTaxonomyDependenciesComplete();

        $db = db_connect();
        $db->table('import_offsets')->where('source_key', 'indicia-occurrences:occurrences')->update(['is_complete' => 1]);

        $this->authenticateAs('imports-admin-rarity@example.com', 'admin');

        $mock = $this->createMock(TaxonRarityService::class);
        $mock->expects($this->once())
            ->method('run')
            ->with(false)
            ->willReturn([
                'status' => 'success',
                'fetched' => 8,
                'inserted' => 0,
                'updated' => 6,
                'skipped' => 2,
                'errors' => 0,
            ]);

        \Config\Services::injectMock('taxonRarityService', $mock);

        $result = $this->post('imports/run', [
            'source_key' => 'derived-stats:taxon_rarity',
        ]);

        $result->assertStatus(302);
        $result->assertRedirectTo(site_url('imports'));
        $result->assertSessionHas('warning');

        $queueRow = $db->table('import_task_queue')
            ->where('source_key', 'derived-stats:taxon_rarity')
            ->orderBy('id', 'desc')
            ->get()
            ->getRowArray();

        $this->assertNull($queueRow);

        $runRow = $db->table('import_runs')
            ->where('source_key', 'derived-stats:taxon_rarity')
            ->orderBy('id', 'desc')
            ->get()
            ->getRowArray();

        $this->assertIsArray($runRow);
        $this->assertSame('success', (string) $runRow['status']);
        $this->assertSame(8, (int) $runRow['fetched_count']);
        $this->assertSame(2, (int) $runRow['skipped_count']);
    }

    public function testRunDerivedTaxonStatsTask(): void
    {
        $this->markTaxonomyDependenciesComplete();

        $db = db_connect();
        $db->table('import_offsets')->where('source_key', 'indicia-occurrences:occurrences')->update(['is_complete' => 1]);
        $db->table('import_offsets')->insertBatch([
            [
                'source_key' => 'nbn-occurrences:occurrences',
                'next_offset' => 0,
                'next_checkpoint' => null,
                'is_complete' => 1,
            ],
            [
                'source_key' => 'derived-stats:taxon_year_stats',
                'next_offset' => 0,
                'next_checkpoint' => null,
                'is_complete' => 1,
            ],
        ]);

        $this->authenticateAs('imports-admin-taxon-stats@example.com', 'admin');

        $mock = $this->createMock(TaxonStatsService::class);
        $mock->expects($this->once())
            ->method('run')
            ->with(false)
            ->willReturn([
                'status' => 'success',
                'fetched' => 6,
                'processed' => 6,
                'inserted' => 6,
                'updated' => 0,
                'not changed' => 0,
                'skipped' => 0,
                'errors' => 0,
            ]);

        \Config\Services::injectMock('taxonStatsService', $mock);

        $result = $this->post('imports/run', [
            'source_key' => 'derived-stats:taxon_stats',
        ]);

        $result->assertStatus(302);
        $result->assertRedirectTo(site_url('imports'));
        $result->assertSessionHas('message');

        $queueRow = $db->table('import_task_queue')
            ->where('source_key', 'derived-stats:taxon_stats')
            ->orderBy('id', 'desc')
            ->get()
            ->getRowArray();

        $this->assertNull($queueRow);

        $runRow = $db->table('import_runs')
            ->where('source_key', 'derived-stats:taxon_stats')
            ->orderBy('id', 'desc')
            ->get()
            ->getRowArray();

        $this->assertIsArray($runRow);
        $this->assertSame('success', (string) $runRow['status']);
        $this->assertSame(6, (int) $runRow['fetched_count']);
        $this->assertSame(6, (int) $runRow['inserted_count']);
    }

    private function seedImportOffsets(): void
    {
        $db = db_connect();
        $db->table('import_offsets')->emptyTable();
        $db->table('import_task_queue')->emptyTable();
        $db->table('import_runs')->emptyTable();

        $db->table('import_offsets')->insertBatch([
            [
                'source_key' => 'indicia-taxonomy:recording_schemes',
                'next_offset' => 100,
                'next_checkpoint' => null,
                'is_complete' => 1,
            ],
            [
                'source_key' => 'indicia-taxonomy:geographic_regions',
                'next_offset' => 100,
                'next_checkpoint' => null,
                'is_complete' => 1,
            ],
            [
                'source_key' => 'indicia-taxonomy:taxon_groups',
                'next_offset' => 45,
                'next_checkpoint' => null,
                'is_complete' => 0,
            ],
            [
                'source_key' => 'indicia-taxonomy:taxon_ranks',
                'next_offset' => 100,
                'next_checkpoint' => null,
                'is_complete' => 1,
            ],
            [
                'source_key' => 'indicia-taxonomy:taxa',
                'next_offset' => 0,
                'next_checkpoint' => null,
                'is_complete' => 0,
            ],
            [
                'source_key' => 'indicia-taxonomy:taxon_names',
                'next_offset' => 0,
                'next_checkpoint' => null,
                'is_complete' => 0,
            ],
            [
                'source_key' => 'indicia-taxonomy:grid_square_stats',
                'next_offset' => 0,
                'next_checkpoint' => null,
                'is_complete' => 0,
            ],
            [
                'source_key' => 'indicia-occurrences:occurrences',
                'next_offset' => 0,
                'next_checkpoint' => 'abc123',
                'is_complete' => 0,
            ],
        ]);
    }

    private function markTaxonomyDependenciesComplete(): void
    {
        $db = db_connect();

        $db->table('import_offsets')
            ->whereIn('source_key', [
                'indicia-taxonomy:recording_schemes',
                'indicia-taxonomy:geographic_regions',
                'indicia-taxonomy:taxon_groups',
                'indicia-taxonomy:taxon_ranks',
                'indicia-taxonomy:taxa',
                'indicia-taxonomy:taxon_names',
                'indicia-taxonomy:grid_square_stats',
            ])
            ->update([
                'is_complete' => 1,
            ]);
    }

    private function authenticateAs(string $email, string $group): void
    {
        $this->actingAs($this->makeUser($email, $group));
        $this->withSession($_SESSION);
    }

    /**
     * Return CSRF fields required by protected POST routes.
     *
     * @return array<string, string> CSRF token name and hash.
     */
    private function csrfFields(): array
    {
        return [csrf_token() => csrf_hash()];
    }

    private function makeUser(string $email, string $group)
    {
        /** @var UserModel $users */
        $users = model(setting('Auth.userProvider'));

        $user = $users->createNewUser([
            'username' => strstr($email, '@', true),
            'email' => $email,
            'password' => 'Password123!',
        ]);

        $users->save($user);

        $saved = $users->findById($users->getInsertID());
        $saved->activate();
        $users->save($saved);

        if ($group !== 'user') {
            $saved->addGroup($group);
        }

        return $saved;
    }
}
