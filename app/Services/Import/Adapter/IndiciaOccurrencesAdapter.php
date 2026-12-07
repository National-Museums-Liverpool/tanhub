<?php

namespace App\Services\Import\Adapter;

use App\Services\Import\Support\OsgbGridReferenceBuilder;
use CodeIgniter\HTTP\CURLRequest;
use RuntimeException;

/**
 * Fetches normalized occurrence records from an Indicia occurrences API endpoint.
 */
class IndiciaOccurrencesAdapter implements OccurrenceSourceAdapterInterface
{
    /**
     * @var OsgbGridReferenceBuilder
     */
    private readonly OsgbGridReferenceBuilder $osgbGridReferenceBuilder;

    /**
     * Initialize the Indicia occurrence adapter.
     *
     * @param CURLRequest                         $client                    HTTP client.
     * @param array<string, mixed>                $config                    Adapter configuration.
     * @param int                                 $timeout                   HTTP timeout in seconds.
     * @param OsgbGridReferenceBuilder|null      $osgbGridReferenceBuilder  Grid reference helper.
     */
    public function __construct(
        private readonly CURLRequest $client,
        private readonly array $config,
        private readonly int $timeout,
        ?OsgbGridReferenceBuilder $osgbGridReferenceBuilder = null,
    ) {
        $this->osgbGridReferenceBuilder = $osgbGridReferenceBuilder ?? new OsgbGridReferenceBuilder();

        $logConfig = $config;
        $logConfig['secret'] = '***';

        log_message('debug', 'IndiciaOccurrencesAdapter initialized with config: ' . json_encode($logConfig));
    }

    /**
     * Fetch one normalized page of records.
     */
    public function fetchPage(?string $checkpoint, int $limit): ImportPage
    {
        $endpoint = $this->resolveEndpoint();

        if ($endpoint === '') {
            throw new RuntimeException('Indicia endpoint is not configured. Set Config\\Import.indiciaWarehouseUrl or occurrenceSources.indicia.endpoint.');
        }

        $apiQuery = $this->buildApiQuery();
        $requestBody = $this->buildSearchBody($checkpoint, $limit);
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];

        $projectId = trim((string) ($this->config['project_id'] ?? ''));
        $username = trim((string) ($this->config['username'] ?? ''));
        $secret = trim((string) ($this->config['secret'] ?? ''));

        if ($projectId !== '') {
            $headers['X-Project-Id'] = $projectId;
        }

        if ($username !== '' && $secret !== '') {
            $headers['Authorization'] = "USER:$username:SECRET:$secret";
        }

        $response = $this->client->post($endpoint, [
            'headers' => $headers,
            'query' => $apiQuery,
            'body' => json_encode($requestBody, JSON_THROW_ON_ERROR),
            'http_errors' => false,
            'timeout' => $this->timeout,
        ]);

        if ($response->getStatusCode() >= 400) {
            $body = trim((string) $response->getBody());
            $bodyPreview = $body === '' ? '' : ' Response: ' . substr($body, 0, 500);
            throw new RuntimeException('Indicia request failed with status ' . $response->getStatusCode() . '.' . $bodyPreview);
        }

        $payload = json_decode($response->getBody(), true);

        if (! is_array($payload)) {
            throw new RuntimeException('Indicia response was not valid JSON object/array.');
        }

        $records = $this->extractRecords($payload);
        $normalized = [];
        $lastCheckpointValue = $checkpoint;
        $checkpointField = (string) ($this->config['checkpoint_field'] ?? 'metadata.tracking');

        foreach ($records as $record) {
            if (! is_array($record)) {
                continue;
            }

            $normalizedRecord = $this->normalizeRecord($record);

            $checkpointValue = $this->stringFromPath($record, $checkpointField);

            if ($checkpointValue !== null) {
                $lastCheckpointValue = $checkpointValue;
                $normalizedRecord['_checkpoint'] = $lastCheckpointValue;
            }

            $normalized[] = $normalizedRecord;
        }

        $hasMore = count($records) >= $limit;

        if (isset($payload['has_more']) && is_bool($payload['has_more'])) {
            $hasMore = $payload['has_more'];
        }

        if (isset($payload['meta']) && is_array($payload['meta'])) {
            $returnedCount = (int) ($payload['meta']['count'] ?? count($records));
            $total = (int) ($payload['meta']['total'] ?? 0);
            $offset = (int) ($payload['meta']['offset'] ?? 0);
            $hasMore = $offset + $returnedCount < $total;
        }

        if (isset($payload['hits']['total'])) {
            $totalRaw = $payload['hits']['total'];
            $total = is_array($totalRaw) ? (int) ($totalRaw['value'] ?? 0) : (int) $totalRaw;
            $hasMore = count($records) < $total && count($records) >= $limit;
        }

        return new ImportPage($normalized, $lastCheckpointValue, $hasMore);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildApiQuery(): array
    {
        $query = (array) ($this->config['query'] ?? []);

        $projectId = trim((string) ($this->config['project_id'] ?? ''));

        if ($projectId !== '' && ! isset($query['proj_id'])) {
            $query['proj_id'] = $projectId;
        }

        return array_filter($query, static fn ($value): bool => $value !== null && $value !== '');
    }

    /**
     * Fetch the Indicia IDs of taxon groups for a report filter param.
     *
     * @return string
     */
    private function getTaxonGroupIndiciaIdsAsReportParam(array $taxonGroups): array {
      // Load the taxon groups from the MySQL database and extract the Indicia
      // IDs for the configured groups.
      $db = db_connect();
      $taxonGroups = $db->table('taxon_groups')
        ->select('indicia_taxon_group_id')
        ->where('deleted_at', null)
        // Exclude groups only included to allow a complete taxonomic hierarchy
        // to be imported, but not intended for use in the app.
        ->where('implied', 0)
        ->whereIn('title', $taxonGroups)
        ->get()
        ->getResultArray();
      return array_column($taxonGroups, 'indicia_taxon_group_id');
    }

    /**
     * Build a combined scope while keeping each type/name match nested together.
     *
     * @param string|null $checkpoint Last persisted tracking value.
     * @param int         $limit Maximum page size.
     *
     * @return array<string, mixed>
     */
    private function buildSearchBody(?string $checkpoint, int $limit): array
    {
        // Default filters. As tanhub is a public API, we only want sensitive
        // data at blurred precision, released, non-trial, non-confidential
        // non-private data. This should also be enforced in the Indicia
        // warehouse proxy, but we want to be sure.
        $mustFilters = [
            ['term' => ['metadata.confidential' => false]],
            ['term' => ['metadata.private' => false]],
            ['term' => ['metadata.trial' => false]],
            ['term' => ['metadata.release_status' => 'R']],
            ['query_string' => ['query' => '((metadata.sensitivity_blur:B) OR (!metadata.sensitivity_blur:*))']],
        ];

        $taxonGroups = $this->normalisedListValues($this->config['taxon_groups'] ?? []);
        $geographicGroups = $this->config['geographic_regions'] ?? [];

        if ($taxonGroups !== []) {
            $mustFilters[] = [
                'terms' => ['taxon.group_id' => $this->getTaxonGroupIndiciaIdsAsReportParam($taxonGroups)],
            ];
        }

        if ($this->config['min_taxon_rank_sort_order'] ?? null) {
            $mustFilters[] = ['range' => ['taxon.taxon_rank_sort_order' => ['gte' => $this->config['min_taxon_rank_sort_order'] ?? 0]]];
        }

        $geographyClauses = [];
        foreach ($geographicGroups as $group) {
            $geographyClauses[] = [
                'nested' => [
                    'path' => 'location.higher_geography',
                    'query' => [
                        'bool' => [
                            'must' => [
                                ['terms' => ['location.higher_geography.name.keyword' => array_column($group['locations'], 'irecordName')]],
                                ['term' => ['location.higher_geography.type.keyword' => $group['indiciaLocationType']]],
                            ],
                        ],
                    ],
                ],
            ];
        }
        if ($geographyClauses !== []) {
            $mustFilters[] = ['bool' => ['should' => $geographyClauses, 'minimum_should_match' => 1]];
        }

        if ($checkpoint !== null && $checkpoint !== '') {
            $mustFilters[] = [
                'range' => [
                    'metadata.tracking' => [
                        'gt' => is_numeric($checkpoint) ? (int) $checkpoint : $checkpoint,
                    ],
                ],
            ];
        }

        if ($this->config['maximum_coordinate_uncertainty_in_meters'] !== 0) {
            $maxUncertainty = (int) $this->config['maximum_coordinate_uncertainty_in_meters'];
            $mustFilters[] = [
                'range' => [
                    'location.coordinate_uncertainty_in_meters' => [
                        'lte' => $maxUncertainty,
                    ],
                ],
            ];
        }

        $query = [
            'bool' => [
                'filter' => $mustFilters,
            ],
        ];

        return [
            'size' => max(1, $limit),
            'track_total_hits' => true,
            'sort' => [
                ['metadata.tracking' => ['order' => 'asc']],
            ],
            'query' => $query,
        ];
    }

    /**
     * Resolve the endpoint URL for the Indicia service.
     *
     * @return string The endpoint URL.
     */
    private function resolveEndpoint(): string
    {
        $configuredEndpoint = trim((string) ($this->config['endpoint'] ?? ''));

        if ($configuredEndpoint !== '' && preg_match('#^https?://#i', $configuredEndpoint) === 1) {
            return $configuredEndpoint;
        }

        $warehouseUrl = rtrim((string) ($this->config['warehouse_url'] ?? ''), '/');

        if ($warehouseUrl === '') {
            return '';
        }

        $path = $configuredEndpoint !== ''
            ? $configuredEndpoint
            : (string) ('/index.php/services/rest/' . ($this->config['es_endpoint'] ?? 'occurrences') . '/_search/');

        $path = '/' . ltrim($path, '/');

        return $warehouseUrl . $path;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int, array<string, mixed>>
     */
    private function extractRecords(array $payload): array
    {
        $recordsKey = (string) ($this->config['records_key'] ?? 'occurrences');

        if (isset($payload[$recordsKey]) && is_array($payload[$recordsKey])) {
            return $this->normaliseExtractedRecords($payload[$recordsKey]);
        }

        if (isset($payload['records']) && is_array($payload['records'])) {
            return $this->normaliseExtractedRecords($payload['records']);
        }

        if (isset($payload['data']) && is_array($payload['data'])) {
            return $this->normaliseExtractedRecords($payload['data']);
        }

        if (isset($payload['hits']['hits']) && is_array($payload['hits']['hits'])) {
            return $this->normaliseExtractedRecords($payload['hits']['hits']);
        }

        if (array_is_list($payload)) {
            return $this->normaliseExtractedRecords($payload);
        }

        return [];
    }

    /**
     * @param array<int, mixed> $records
     * @return array<int, array<string, mixed>>
     */
    private function normaliseExtractedRecords(array $records): array
    {
        $normalised = [];

        foreach ($records as $record) {
            if (! is_array($record)) {
                continue;
            }

            // Elasticsearch can wrap docs as {_id, _source: {...}}.
            if (isset($record['_source']) && is_array($record['_source'])) {
                $source = $record['_source'];
                $source['_id'] = (string) ($record['_id'] ?? ($source['_id'] ?? ''));
                $normalised[] = $source;
                continue;
            }

            $normalised[] = $record;
        }

        return $normalised;
    }

    /**
     * Normalize an Indicia occurrence record for persistence.
     *
     * @param array<string, mixed> $record Raw Indicia occurrence record.
     *
     * @return array<string, mixed> Normalized occurrence record.
     */
    private function normalizeRecord(array $record): array
    {
        $point = explode(',', (string) $this->valueFromPath($record, 'location.point'));
        $gridRef = (string) ($this->stringFromPath($record, 'location.output_sref'));
        $gridRefSystem = (string) ($this->stringFromPath($record, 'location.output_sref_system'));
        $gridRef2km = $this->osgbGridReferenceBuilder->calculateDintyTetrad($gridRef);
        return [
            'remote_id' => (string) ($record['id'] ?? ''),
            // Indicia ES data doesn't currently hold the organism key.
            'taxon_identifier' => null,
            // So we can use the accepted name TVK as a unique ID instead.
            'scientific_name_identifier' => (string) $this->stringFromPath($record, 'taxon.accepted_taxon_id'),
            'given_name_identifier' => (string) $this->stringFromPath($record, 'taxon.taxon_id'),
            'from_date' => $this->valueFromPath($record, 'event.date_start') ?? null,
            'to_date' => $this->valueFromPath($record, 'event.date_end') ?? null,
            'grid_ref' => $gridRef,
            'grid_ref_system' => $gridRefSystem,
            'grid_ref_2km' => $gridRef2km,
            'locality' => $this->valueFromPath($record, 'location.verbatim_locality') ?? null,
            'recorded_by' => $this->valueFromPath($record, 'event.recorded_by') ?? null,
            'identified_by' => $this->valueFromPath($record, 'identification.identified_by') ?? null,
            'identification_verification_status' => $this->valueFromPath($record, 'identification.verification_status'),
            'license' => $this->valueFromPath($record, 'metadata.licence_code') ?? null,
            'sex' => $this->valueFromPath($record, 'occurrence.sex') ?? null,
            'life_stage' => $this->valueFromPath($record, 'occurrence.life_stage') ?? null,
            'organism_quantity' => $this->valueFromPath($record, 'occurrence.organism_quantity')
                ?? $this->valueFromPath($record, 'occurrence.individual_count')
                ?? null,
            'latitude' => $point[0] ?? null,
            'longitude' => $point[1] ?? null,
            'coordinate_uncertainty_in_meters' => $this->valueFromPath($record, 'location.coordinate_uncertainty_in_meters') ?? null,
        ];
    }

    /**
     * @param mixed $value
     */
    private function normalisedListValues($value): array
    {
        $values = is_array($value) ? $value : explode(',', (string) $value);
        $normalised = [];

        foreach ($values as $item) {
            if (! is_scalar($item)) {
                continue;
            }

            $string = trim((string) $item, " \t\n\r\0\x0B\"'");

            if ($string === '') {
                continue;
            }

            $normalised[] = $string;
        }

        return array_values(array_unique($normalised));
    }

    /**
     * @param array<string, mixed> $record
     */
    private function valueFromPath(array $record, string $path): mixed
    {
        $segments = explode('.', $path);
        $value = $record;

        foreach ($segments as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return null;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function stringFromPath(array $record, string $path): ?string
    {
        $value = $this->valueFromPath($record, $path);

        if (! is_scalar($value)) {
            return null;
        }

        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }
}
