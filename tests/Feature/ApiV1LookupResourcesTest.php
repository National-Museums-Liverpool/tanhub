<?php

namespace Tests;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use App\Database\Migrations\AddNbnOccurrenceAttribution;
use App\Database\Migrations\AddOccurrenceLicense;

/**
 * @internal
 */
final class ApiV1LookupResourcesTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private ?AddNbnOccurrenceAttribution $attributionMigration = null;

    private ?AddOccurrenceLicense $licenseMigration = null;

    /**
     * Prepare lookup fixtures and independent anonymous route budgets for each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->clearAttributeApiBuckets();
        $this->ensureLookupTables();
        if (! db_connect()->fieldExists('nbn_resource_id', 'occurrences')) {
            require_once APPPATH . 'Database/Migrations/2026-11-20-150000_AddNbnOccurrenceAttribution.php';
            $this->attributionMigration = new AddNbnOccurrenceAttribution();
            $this->attributionMigration->up();
        }
        if (! db_connect()->fieldExists('license', 'occurrences')) {
            require_once APPPATH . 'Database/Migrations/2026-12-07-160000_AddOccurrenceLicense.php';
            $this->licenseMigration = new AddOccurrenceLicense();
            $this->licenseMigration->up();
        }

        $this->seedLookupData();
    }

    protected function tearDown(): void
    {
        $this->attributionMigration?->down();
        $this->licenseMigration?->down();
        parent::tearDown();
    }

    public function testOccurrenceAttributionGroupsUseTheFullVisibleFilteredResult(): void
    {
        $db = db_connect();
        $db->table('nbn_providers')->insert(['uid' => 'dp-api', 'name' => 'API provider']);
        $providerId = $db->insertID();
        $db->table('nbn_resources')->insert(['uid' => 'dr-api', 'name' => 'API resource']);
        $resourceId = $db->insertID();
        $db->table('occurrences')->where('unique_key', 'NBN:123456789')
            ->update([
                'nbn_resource_id' => $resourceId,
                'nbn_provider_id' => $providerId,
                'nbn_license' => 'CC-BY',
                'license' => 'CC-BY-DIRECT',
            ]);
        $db->table('occurrences')->where('unique_key', 'NBN:BLOCKED001')
            ->update(['nbn_provider_id' => $providerId]);
        $first = $db->table('occurrences')->where('unique_key', 'NBN:123456789')->get()->getRowArray();
        unset($first['id']);
        $db->table('occurrences')->insert(array_replace($first, [
            'unique_key' => 'NBN:API-PAIR', 'nbn_provider_id' => null, 'from_date' => '2024-06-01',
        ]));

        try {
            $response = $this->get('api/v1/occurrences/NBN:123456789');
            $response->assertStatus(200);
            $item = json_decode($response->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('CC-BY-DIRECT', $item['license']);
            $this->assertSame('dp-api', $item['data_provider_uid']);

            $db->table('occurrences')->where('unique_key', 'NBN:123456789')->update(['license' => null]);
            $response = $this->get('api/v1/occurrences/NBN:123456789');
            $response->assertStatus(200);
            $item = json_decode($response->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('CC-BY', $item['license']);

            $response = $this->get('api/v1/occurrences/data-resources?limit=1&include=taxon&taxon__scientific_name[contains]=bombus');
            $response->assertStatus(200);
            $list = json_decode($response->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(2, $list['meta']['total']);
            $this->assertSame(1, $list['meta']['count']);
            $this->assertNull($list['data'][0]['data_provider_uid']);
            $this->assertNotNull($list['links']['next']);
            $response = $this->get('api/v1/occurrences/data-resources?limit=1&offset=1&include=taxon&taxon__scientific_name[contains]=bombus');
            $response->assertStatus(200);
            $list = json_decode($response->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame([
                'data_resource_uid' => 'dr-api', 'data_resource_name' => 'API resource',
                'data_provider_uid' => 'dp-api', 'data_provider_name' => 'API provider',
            ], $list['data'][0]);

            $response = $this->get('api/v1/occurrences/data-providers?unique_key=NBN:BLOCKED001');
            $response->assertStatus(200);
            $list = json_decode($response->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame([], $list['data']);
        } finally {
            $db->table('occurrences')->delete(['unique_key' => 'NBN:API-PAIR']);
            $db->table('occurrences')->where('unique_key', 'NBN:123456789')
                ->update([
                    'nbn_resource_id' => null,
                    'nbn_provider_id' => null,
                    'nbn_license' => null,
                    'license' => null,
                ]);
            $db->table('occurrences')->where('unique_key', 'NBN:BLOCKED001')->update(['nbn_provider_id' => null]);
            $db->table('nbn_resources')->delete(['id' => $resourceId]);
            $db->table('nbn_providers')->delete(['id' => $providerId]);
        }
    }

    /**
     * Expand and filter the same exact taxon's attributes on every supported resource.
     */
    public function testConfiguredAttributesAcrossTaxonResources(): void
    {
        $configuration = config(\Config\TaxonAttributes::class);
        $previous = $configuration->attributes;
        $migration = $this->seedAttributeData();
        try {
            foreach (['taxa', 'taxon-names', 'occurrences', 'taxon-stats', 'taxon-year-stats'] as $resource) {
                $include = $resource === 'taxa' ? 'taxon-attributes' : 'taxon,taxon-attributes';
                $result = $this->get('api/v1/' . $resource . '?' . http_build_query([
                    'include' => $include, 'attribute__sqs' => ['gte' => '1'],
                    'attribute__habitat' => ['in' => 'indicia:101,indicia:102'],
                    'sort' => '-attribute__habitat,attribute__sqs',
                ]));
                $result->assertStatus(200);
                $json = json_decode((string) $result->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
                $this->assertNotEmpty($json['data'], $resource);
                foreach ($json['data'] as $row) {
                    $this->assertSame([1], $row['taxon_attributes']['sqs'], $resource);
                    $this->assertCount(2, $row['taxon_attributes']['habitat'], $resource);
                    $this->assertArrayNotHasKey('__attribute_taxon_id', $row);
                }
                $this->assertSame(count($json['data']), $json['meta']['total'], $resource);
            }
            $result = $this->get('api/v1/taxa/NHMSYS0021054498?include=taxon-attributes');
            $result->assertStatus(200);
            $item = json_decode((string) $result->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame([1], $item['taxon_attributes']['sqs']);
        } finally {
            $migration->down();
            $configuration->attributes = $previous;
        }
    }

    /**
     * Public discovery is scoped, typed and does not expose blocked-only terms.
     */
    public function testAttributeDiscoveryAndInvalidPredicates(): void
    {
        $configuration = config(\Config\TaxonAttributes::class);
        $previous = $configuration->attributes;
        $migration = $this->seedAttributeData();
        try {
            $result = $this->get('api/v1/taxon-attributes/sqs');
            $result->assertStatus(200);
            $item = json_decode((string) $result->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertFalse($item['multi_value']);
            $result = $this->get('api/v1/taxon-attribute-terms?attribute_key=habitat');
            $result->assertStatus(200);
            $json = json_decode((string) $result->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertCount(2, $json['data']);
            db_connect()->table('taxon_attribute_terms')->update(['label' => 'Same label']);
            db_connect()->table('taxon_attributes')->update(['label' => 'Same label']);
            foreach ([0 => ['habitat', 'indicia:101'], 1 => ['sqs', 'indicia:102']] as $offset => [$key, $term]) {
                foreach ([
                    'taxon-attributes' => $key,
                    'taxon-attribute-terms' => $term,
                ] as $resource => $expected) {
                    $page = $this->get('api/v1/' . $resource . '?sort=label&limit=1&offset=' . $offset);
                    $page->assertStatus(200);
                    $body = json_decode((string) $page->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
                    $this->assertSame($expected, $body['data'][0]['key']);
                }
            }
            foreach ([
                'attribute__sqs[gte]=1.5', 'attribute__habitat[contains]=wood',
                'attribute__unknown=1', 'attribute__sqs[eq]=null&attribute__sqs[gte]=1',
                'sort=attribute__unknown',
            ] as $query) {
                $this->get('api/v1/taxa?' . $query)->assertStatus(400);
            }
            $this->get('api/v1/occurrences?include=taxon-attributes')->assertStatus(400);
            $this->get('api/v1/occurrences?attribute__sqs=1')->assertStatus(400);
        } finally {
            $migration->down();
            $configuration->attributes = $previous;
        }
    }

    /**
     * Install real attribute tables alongside the existing lookup fixtures.
     *
     * @return \App\Database\Migrations\CreateTaxonAttributes Migration used for scoped cleanup.
     */
    private function seedAttributeData(): \App\Database\Migrations\CreateTaxonAttributes
    {
        require_once APPPATH . 'Database/Migrations/2026-11-09-100000_CreateTaxonAttributes.php';
        $migration = new \App\Database\Migrations\CreateTaxonAttributes(\Config\Database::forge());
        $migration->up();
        $db = db_connect();
        foreach (['taxon_attribute_values', 'taxon_attribute_terms', 'taxon_attributes'] as $table) {
            $db->table($table)->emptyTable();
        }
        config(\Config\TaxonAttributes::class)->attributes = [
            'sqs' => ['id' => 24, 'label' => 'SQS', 'type' => 'integer', 'multiValue' => false],
            'habitat' => ['id' => 16, 'label' => 'Habitat', 'type' => 'term', 'multiValue' => true],
        ];
        $service = new \App\Services\TaxonAttributeService($db);
        $db->transBegin();
        $service->replace(1, [
            'sqs' => ['termlist_id' => null, 'values' => [['value' => 1, 'label' => null]]],
            'habitat' => ['termlist_id' => 627, 'values' => [
                ['value' => 101, 'label' => 'Woodland'], ['value' => 102, 'label' => 'Scrub'],
            ]],
        ]);
        $this->assertTrue($db->transCommit());

        return $migration;
    }

    /**
     * Reset only affected anonymous lookup buckets without touching rate-limit test fixtures.
     */
    private function clearAttributeApiBuckets(): void
    {
        foreach (['taxa', 'taxon-names', 'occurrences', 'taxon-stats', 'taxon-year-stats',
            'taxon-attributes', 'taxon-attribute-terms', 'taxon-attributes/sqs', 'taxa/NHMSYS0021054498'] as $resource) {
            foreach (['api/v1/', '/api/v1/'] as $prefix) {
                foreach (['ip:127.0.0.1', 'ip:::1', 'ip:0.0.0.0'] as $identity) {
                    service('throttler')->remove('api_v1_' . sha1($prefix . $resource . '|' . $identity));
                }
            }
        }
    }

    public function testDataSourcesListReturnsEnvelope(): void
    {
        $result = $this->get('api/v1/data-sources?abbr[eq]=NBN');

        $result->assertStatus(200);
        $result->assertHeader('Content-Type', 'application/json; charset=UTF-8');

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertIsArray($json);
        $this->assertArrayHasKey('data', $json);
        $this->assertArrayHasKey('meta', $json);
        $this->assertArrayHasKey('links', $json);
        $this->assertSame('NBN', $json['data'][0]['abbr']);
    }

    public function testTaxonGroupsListSupportsSortFilterAndPagination(): void
    {
        $result = $this->get('api/v1/taxon-groups?friendly[contains]=bee&sort=-title&limit=1&offset=0');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(1, $json['meta']['limit']);
        $this->assertSame(0, $json['meta']['offset']);
        $this->assertSame(1, $json['meta']['count']);
        $this->assertSame('Bees', $json['data'][0]['title']);
        $this->assertSame(1, $json['data'][0]['implied']);
    }

    public function testPaginationRejectsLimitBelowMinimum(): void
    {
        $result = $this->get('api/v1/data-sources?limit=0');

        $result->assertStatus(400);
        $result->assertHeader('Content-Type', 'application/problem+json; charset=UTF-8');

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(400, $json['status']);
        $this->assertSame('Invalid pagination parameter', $json['title']);
        $this->assertStringContainsString('limit must be between 1 and 10000', $json['detail']);
    }

    public function testPaginationRejectsNegativeOffset(): void
    {
        $result = $this->get('api/v1/data-sources?offset=-1');

        $result->assertStatus(400);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(400, $json['status']);
        $this->assertSame('Invalid pagination parameter', $json['title']);
        $this->assertStringContainsString('offset must be 0 or greater', $json['detail']);
    }

    public function testTaxonGroupsListSupportsMultipleSortFields(): void
    {
        $result = $this->get('api/v1/taxon-groups?sort=implied,title');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(2, $json['meta']['count']);
        $this->assertSame('Birds', $json['data'][0]['title']);
        $this->assertSame('Bees', $json['data'][1]['title']);
    }

    public function testTaxonGroupsRejectInvalidSortField(): void
    {
        $result = $this->get('api/v1/taxon-groups?sort=blocked');

        $result->assertStatus(400);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(400, $json['status']);
        $this->assertSame('Invalid sort parameter', $json['title']);
        $this->assertStringContainsString('Unsupported sort field: blocked', $json['detail']);
    }

    public function testDataSourcesSupportsInFilterOperator(): void
    {
        $result = $this->get('api/v1/data-sources?abbr[in]=NBN,iRecord');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(2, $json['meta']['count']);
    }

    public function testTaxaSupportsNullEqFilterOperator(): void
    {
        $result = $this->get('api/v1/taxa?reporting_only=false&scientific_name_authorship[eq]=null&sort=scientific_name');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(1, $json['meta']['count']);
        $this->assertSame('Apidae', $json['data'][0]['scientific_name']);
    }

    /**
     * Designations expose two strings and retain whole-list equality/in semantics.
     */
    public function testDesignationListFieldsAndFilters(): void
    {
        db_connect()->table('taxa')->where('id', 1)->update([
            'gb_red_list' => 'LC;VU', 'gb_status' => 'Na;Nb',
        ]);
        foreach ([
            'gb_red_list[eq]=LC' => 0,
            'gb_red_list[in]=LC,VU' => 0,
            'gb_red_list[eq]=LC%3BVU' => 1,
            'gb_red_list[in]=LC%3BVU,EN' => 1,
            'gb_status[eq]=Na%3BNb' => 1,
            'gb_status[contains]=Nb' => 1,
        ] as $filter => $expected) {
            $result = $this->get('api/v1/taxa?' . $filter . '&sort=gb_status');
            $result->assertStatus(200);
            $json = json_decode((string) $result->response()->getBody(), true);
            $this->assertSame($expected, $json['meta']['count'], $filter);
            if ($expected === 1) {
                $this->assertSame('LC;VU', $json['data'][0]['gb_red_list']);
                $this->assertSame('Na;Nb', $json['data'][0]['gb_status']);
                $this->assertArrayNotHasKey('conservation_status', $json['data'][0]);
            }
        }
        $this->get('api/v1/taxa?conservation_status[eq]=LC')->assertStatus(400);
        $this->get('api/v1/taxa?sort=conservation_status')->assertStatus(400);
        $result = $this->get('api/v1/taxa?reporting_only=false&gb_status[eq]=null');
        $result->assertStatus(200);
        $json = json_decode((string) $result->response()->getBody(), true);
        $this->assertSame(1, $json['meta']['count']);
        $this->assertNull($json['data'][0]['gb_status']);
    }

    /**
     * Every existing taxon expansion carries both lists without leaking the old field.
     */
    public function testDesignationListsAcrossIncludedTaxonResources(): void
    {
        db_connect()->table('taxa')->where('id', 1)->update([
            'gb_red_list' => 'LC;VU', 'gb_status' => 'Na;Nb',
        ]);
        foreach (['occurrences', 'taxon-names', 'taxon-stats', 'taxon-year-stats'] as $resource) {
            $result = $this->get('api/v1/' . $resource . '?include=taxon'
                . '&taxon__gb_status[eq]=Na%3BNb&sort=taxon__gb_red_list');
            $result->assertStatus(200);
            $json = json_decode((string) $result->response()->getBody(), true);
            $this->assertNotEmpty($json['data'], $resource);
            foreach ($json['data'] as $row) {
                $this->assertSame('LC;VU', $row['taxon__gb_red_list']);
                $this->assertSame('Na;Nb', $row['taxon__gb_status']);
                $this->assertArrayNotHasKey('taxon__conservation_status', $row);
            }
            $this->get('api/v1/' . $resource . '?include=taxon&taxon__conservation_status[eq]=LC')
                ->assertStatus(400);
            $result = $this->get('api/v1/' . $resource);
            $result->assertStatus(200);
            $json = json_decode((string) $result->response()->getBody(), true);
            foreach ($json['data'] as $row) {
                $this->assertArrayNotHasKey('taxon__gb_status', $row);
                $this->assertArrayNotHasKey('taxon__gb_red_list', $row);
            }
        }
    }

    /**
     * Every API uses overrides for actual result values, filters, counts and both sort directions.
     */
    public function testGbOverridesAcrossApiResources(): void
    {
        $db = db_connect();
        $db->table('taxa')->where('id', 1)->update([
            'gb_red_list' => 'SOURCE', 'gb_status' => 'SOURCE',
            'gb_red_list_override' => 'BB;CC', 'gb_status_override' => 'BB;CC',
        ]);
        $db->table('taxa')->where('id', 2)->update([
            'blocked' => 0, 'gb_red_list' => 'ZZ', 'gb_status' => 'ZZ',
            'gb_red_list_override' => 'AA', 'gb_status_override' => 'AA',
        ]);
        $db->table('occurrences')->where('id', 2)->update(['blocked' => 0, 'taxon_id' => 2]);
        foreach (['taxa', 'occurrences', 'taxon-names', 'taxon-stats', 'taxon-year-stats'] as $resource) {
            $prefix = $resource === 'taxa' ? '' : 'taxon__';
            $base = 'api/v1/' . $resource . '?include=' . ($resource === 'taxa' ? '' : 'taxon');
            foreach (['gb_red_list', 'gb_status'] as $field) {
                $this->clearAttributeApiBuckets();
                $key = $prefix . $field;
                foreach ([
                    ['eq', 'BB;CC', ['BB;CC']],
                    ['in', 'AA,BB;CC', ['AA', 'BB;CC']],
                    ['contains', 'BB', ['BB;CC']],
                    ['eq', 'SOURCE', []],
                    ['eq', 'ZZ', []],
                    ['gte', 'BB', ['BB;CC']],
                    ['lte', 'AA', ['AA']],
                ] as [$operator, $value, $expected]) {
                    $result = $this->get($base . '&' . http_build_query([
                        $key => [$operator => $value], 'sort' => $key,
                    ]));
                    $result->assertStatus(200);
                    $json = json_decode((string) $result->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
                    $this->assertSame($expected, array_values(array_unique(array_column($json['data'], $key))),
                        $resource . ':' . $key . ':' . $operator . ':' . $value);
                    $this->assertSame(count($json['data']), $json['meta']['total']);
                    foreach ($json['data'] as $row) {
                        $this->assertArrayNotHasKey($key . '_override', $row);
                        $this->assertSame($row[$key] === 'AA' ? 'NHMSYS0099999999' : 'NHMSYS0021054498',
                            $row['taxon_identifier']);
                    }
                }
                foreach (['' => ['AA', 'BB;CC'], '-' => ['BB;CC', 'AA']] as $direction => $expected) {
                    $result = $this->get($base . '&' . http_build_query([
                        $key => ['in' => 'AA,BB;CC'], 'sort' => $direction . $key,
                    ]));
                    $result->assertStatus(200);
                    $json = json_decode((string) $result->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
                    $this->assertSame($expected, array_values(array_unique(array_column($json['data'], $key))));
                }
                $this->get($base . '&' . $key . '_override[eq]=AA')->assertStatus(400);
                $this->get($base . '&sort=' . $key . '_override')->assertStatus(400);
            }
        }
    }

    /**
     * Blank database overrides fall back independently, without inheriting parent designations.
     */
    public function testGbOverrideFallbackAndSingleTaxonRead(): void
    {
        $db = db_connect();
        $db->table('taxa')->where('id', 3)->update(['gb_red_list_override' => 'PARENT']);
        foreach ([null, '', ' ', "\t \n\r\v"] as $blank) {
            $db->table('taxa')->where('id', 1)->update([
                'gb_red_list' => 'LC', 'gb_status' => null,
                'gb_red_list_override' => $blank, 'gb_status_override' => 'Na',
            ]);
            foreach (['taxa', 'occurrences', 'taxon-names', 'taxon-stats', 'taxon-year-stats'] as $resource) {
                $prefix = $resource === 'taxa' ? '' : 'taxon__';
                $result = $this->get('api/v1/' . $resource . '?' . http_build_query([
                    'include' => $resource === 'taxa' ? '' : 'taxon',
                    $prefix . 'gb_red_list' => ['eq' => 'LC'],
                ]));
                $result->assertStatus(200);
                $json = json_decode((string) $result->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
                $this->assertNotEmpty($json['data']);
                foreach ($json['data'] as $row) {
                    $this->assertSame('LC', $row[$prefix . 'gb_red_list']);
                    $this->assertSame('Na', $row[$prefix . 'gb_status']);
                }
            }
        }
        $db->table('taxa')->where('id', 1)->update(['gb_red_list_override' => 'VU', 'gb_status_override' => null]);
        $result = $this->get('api/v1/taxa/NHMSYS0021054498');
        $result->assertStatus(200);
        $json = json_decode((string) $result->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('VU', $json['gb_red_list']);
        $this->assertNull($json['gb_status']);
        $result = $this->get('api/v1/taxa?gb_status[eq]=null');
        $result->assertStatus(200);
        $json = json_decode((string) $result->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $json['meta']['total']);
        $this->assertSame('NHMSYS0021054498', $json['data'][0]['taxon_identifier']);
        $db->table('taxa')->where('id', 1)->update(['gb_red_list_override' => null]);
        $result = $this->get('api/v1/taxa?gb_red_list[eq]=LC');
        $result->assertStatus(200);
        $json = json_decode((string) $result->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('LC', $json['data'][0]['gb_red_list']);
        $this->assertNull($json['data'][0]['gb_status']);
    }

    public function testOccurrencesSupportsGteAndLteFilterOperators(): void
    {
        $gteResult = $this->get('api/v1/occurrences?from_date[gte]=2024-05-11');
        $gteResult->assertStatus(200);
        $gteJson = json_decode((string) $gteResult->response()->getBody(), true);
        $this->assertSame(1, $gteJson['meta']['count']);

        $lteResult = $this->get('api/v1/occurrences?from_date[lte]=2024-05-10');
        $lteResult->assertStatus(200);
        $lteJson = json_decode((string) $lteResult->response()->getBody(), true);
        $this->assertSame(0, $lteJson['meta']['count']);
    }

    public function testInvalidFilterOperatorReturnsProblemDetailsWithInstance(): void
    {
        $result = $this->get('api/v1/taxon-groups?title[foo]=Bee');

        $result->assertStatus(400);
        $result->assertHeader('Content-Type', 'application/problem+json; charset=UTF-8');

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('Invalid filter parameter', $json['title']);
        $this->assertSame(400, $json['status']);
        $this->assertSame('/api/v1/taxon-groups?title%5Bfoo%5D=Bee', $json['instance']);
        $this->assertStringContainsString('Filter operator', $json['detail']);
    }

    public function testTaxonGroupShowReturnsSingleObject(): void
    {
        $result = $this->get('api/v1/taxon-groups/bees');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('bees', $json['external_key']);
        $this->assertSame('Bees', $json['title']);
        $this->assertSame(1, $json['implied']);
    }

    public function testTaxonRanksListSupportsSortFilterAndPagination(): void
    {
        $result = $this->get('api/v1/taxon-ranks?abbr[contains]=sp&sort=-rank&limit=1&offset=0');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(1, $json['meta']['limit']);
        $this->assertSame(0, $json['meta']['offset']);
        $this->assertSame(1, $json['meta']['count']);
        $this->assertSame('Species', $json['data'][0]['rank']);
    }

    public function testTaxonRanksDefaultToReportingRanksAndCanIncludeAllRanks(): void
    {
        $default = $this->get('api/v1/taxon-ranks?sort=sort_order');
        $default->assertStatus(200);
        $defaultJson = json_decode((string) $default->response()->getBody(), true);

        $this->assertSame(1, $defaultJson['meta']['total']);
        $this->assertSame('Species', $defaultJson['data'][0]['rank']);

        $allRanks = $this->get('api/v1/taxon-ranks?reporting_only=false&sort=sort_order');
        $allRanks->assertStatus(200);
        $allRanksJson = json_decode((string) $allRanks->response()->getBody(), true);

        $this->assertSame(2, $allRanksJson['meta']['total']);
    }

    public function testTaxonRankShowReturnsSingleObject(): void
    {
        $result = $this->get('api/v1/taxon-ranks/sp');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('sp', $json['abbr']);
        $this->assertSame('Species', $json['rank']);
    }

    public function testTaxonRankShowIgnoresReportingOnly(): void
    {
        $result = $this->get('api/v1/taxon-ranks/gen?reporting_only=true');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('gen', $json['abbr']);
        $this->assertSame('Genus', $json['rank']);
        $this->assertSame(0, $json['is_reporting']);
    }

    public function testRecordingSchemesListSupportsFilterSortAndPagination(): void
    {
        $result = $this->get('api/v1/recording-schemes?title[contains]=scheme&sort=-title&limit=1&offset=0');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(1, $json['meta']['limit']);
        $this->assertSame(0, $json['meta']['offset']);
        $this->assertSame(1, $json['meta']['count']);
        $this->assertSame('SCHEME-0002', $json['data'][0]['external_key']);
    }

    public function testRecordingSchemeShowReturnsSingleObject(): void
    {
        $result = $this->get('api/v1/recording-schemes/SCHEME-0001');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('SCHEME-0001', $json['external_key']);
        $this->assertSame('Alpha scheme', $json['title']);
    }

    public function testGeographicRegionsListSupportsJoinedFilter(): void
    {
        $result = $this->get('api/v1/geographic-regions?include=data-source&data_source__abbr[eq]=NBN&sort=higher_geography_identifier');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(1, $json['meta']['count']);
        $this->assertSame('SH', (string) $json['data'][0]['higher_geography_identifier']);
        $this->assertSame('NBN', $json['data'][0]['data_source__abbr']);
    }

    public function testGeographicRegionShowReturnsSingleObject(): void
    {
        $result = $this->get('api/v1/geographic-regions/13?include=data-source');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('13', (string) $json['higher_geography_identifier']);
        $this->assertSame('North Hampshire', $json['higher_geography']);
        $this->assertSame('iRecord', $json['data_source__abbr']);
    }

    public function testTaxaListSupportsFiltersAndExcludesBlocked(): void
    {
        $result = $this->get('api/v1/taxa?scientific_name[contains]=bombus&include=taxon-group,recording-scheme');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(1, $json['meta']['count']);
        $this->assertSame('NHMSYS0021054498', $json['data'][0]['taxon_identifier']);
        $this->assertSame('bees', $json['data'][0]['taxon_group__external_key']);
        $this->assertSame('SCHEME-0001', $json['data'][0]['recording_scheme__external_key']);
    }
    public function testTaxaDefaultsToReportingRanksAndCanIncludeAllRanks(): void
    {
        $default = $this->get('api/v1/taxa');
        $default->assertStatus(200);
        $defaultJson = json_decode((string) $default->response()->getBody(), true);

        $this->assertSame(1, $defaultJson['meta']['total']);
        $this->assertSame('NHMSYS0021054498', $defaultJson['data'][0]['taxon_identifier']);

        $allRanks = $this->get('api/v1/taxa?reporting_only=false&sort=taxon_identifier');
        $allRanks->assertStatus(200);
        $allRanksJson = json_decode((string) $allRanks->response()->getBody(), true);

        $this->assertSame(2, $allRanksJson['meta']['total']);
    }

    public function testReportingOnlyRejectsAmbiguousBoolean(): void
    {
        $result = $this->get('api/v1/taxa?reporting_only=yes');

        $result->assertStatus(400);
        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('Invalid reporting_only parameter', $json['title']);
    }

    public function testTaxaIncludeParentTaxonAddsImmediateParentFields(): void
    {
        $result = $this->get('api/v1/taxa?include=parent-taxon');

        $result->assertStatus(200);
        $json = json_decode((string) $result->response()->getBody(), true);
        $first = $json['data'][0];

        $this->assertSame('NHMSYS0021000001', $first['parent_taxon__taxon_identifier']);
        $this->assertSame('Apidae', $first['parent_taxon__scientific_name']);
        $this->assertSame('Genus', $first['parent_taxon__rank']);
    }

    public function testTaxaIncludeTaxonMediaAddsNestedMediaRows(): void
    {
        $result = $this->get('api/v1/taxa?taxon_identifier[eq]=NHMSYS0021054498&include=taxon-media');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);
        $first = $json['data'][0];

        $this->assertArrayHasKey('taxon_media', $first);
        $this->assertIsArray($first['taxon_media']);
        $this->assertCount(1, $first['taxon_media']);
        $this->assertSame('99999999-9999-4999-8999-999999999999', $first['taxon_media'][0]['uuid']);
        $this->assertArrayHasKey('variants', $first['taxon_media'][0]);
        $this->assertArrayHasKey('thumbnail', $first['taxon_media'][0]['variants']);
    }
    public function testTaxonRanksExposeReportingStatus(): void
    {
        $result = $this->get('api/v1/taxon-ranks?abbr[eq]=sp');

        $result->assertStatus(200);
        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(1, $json['data'][0]['is_reporting']);
    }

    public function testTaxonShowReturnsNotFoundForBlockedTaxon(): void
    {
        $result = $this->get('api/v1/taxa/NHMSYS0099999999');

        $result->assertStatus(404);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('Resource not found', $json['title']);
    }

    public function testTaxonNamesListSupportsTaxonIdentifierFilter(): void
    {
        $result = $this->get('api/v1/taxon-names?taxon_identifier[eq]=NHMSYS0021054498&sort=name');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(2, $json['meta']['count']);
        $this->assertSame('NHMSYS0021054498', $json['data'][0]['taxon_identifier']);
    }

    public function testTaxonNameShowReturnsSingleObject(): void
    {
        $result = $this->get('api/v1/taxon-names/3d77f8e7-e2e8-4d74-9d4d-cff4d11130e8');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('3d77f8e7-e2e8-4d74-9d4d-cff4d11130e8', $json['uuid']);
        $this->assertSame('NHMSYS0021054498', $json['taxon_identifier']);
    }

    public function testTaxonNamesExcludeBlockedTaxa(): void
    {
        $result = $this->get('api/v1/taxon-names?taxon_identifier[eq]=NHMSYS0099999999');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(0, $json['meta']['count']);
    }

    public function testTaxonNamesIncludeTaxonMediaAddsNestedMediaRows(): void
    {
        $result = $this->get('api/v1/taxon-names?taxon_identifier[eq]=NHMSYS0021054498&include=taxon-media');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);
        $first = $json['data'][0];

        $this->assertArrayHasKey('taxon_media', $first);
        $this->assertIsArray($first['taxon_media']);
        $this->assertCount(1, $first['taxon_media']);
        $this->assertSame('Specimen image', (string) $first['taxon_media'][0]['caption']);
    }

    public function testOccurrencesListSupportsTaxonFilterAndExcludesBlocked(): void
    {
        $result = $this->get('api/v1/occurrences?taxon_identifier[eq]=NHMSYS0021054498');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(1, $json['meta']['count']);
        $this->assertSame('NBN:123456789', $json['data'][0]['unique_key']);
        $this->assertSame('NHMSYS0021054498', $json['data'][0]['taxon_identifier']);
    }
    public function testOccurrencesRemainExactWhenReportingOnlyIsRequested(): void
    {
        $result = $this->get('api/v1/occurrences?reporting_only=false');

        $result->assertStatus(200);
        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(1, $json['meta']['total']);
        $this->assertSame('NHMSYS0021054498', $json['data'][0]['taxon_identifier']);
    }

    public function testOccurrencesIncludeParentTaxonAddsImmediateParentFields(): void
    {
        $result = $this->get('api/v1/occurrences?include=taxon,parent-taxon');

        $result->assertStatus(200);
        $json = json_decode((string) $result->response()->getBody(), true);
        $first = $json['data'][0];

        $this->assertSame('NHMSYS0021000001', $first['parent_taxon__taxon_identifier']);
        $this->assertSame('Apidae', $first['parent_taxon__scientific_name']);
    }

    public function testOccurrencesListSupportsHigherGeographyIdentifierFilter(): void
    {
        $result = $this->get('api/v1/occurrences?higher_geography_identifier[eq]=SH');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(1, $json['meta']['count']);
        $this->assertSame('SH', (string) $json['data'][0]['higher_geography_identifier']);
    }

    public function testOccurrenceShowReturnsSingleObject(): void
    {
        $result = $this->get('api/v1/occurrences/NBN:123456789');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('NBN:123456789', $json['unique_key']);
        $this->assertSame('NHMSYS0021054498', $json['taxon_identifier']);
    }

    public function testOccurrencesListSupportsIncludeExtensions(): void
    {
        $result = $this->get('api/v1/occurrences?include=taxon,taxon-name,taxon-rank,taxon-group,grid-square-stats,geographic-region');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);
        $first = $json['data'][0];

        $this->assertArrayHasKey('taxon__scientific_name', $first);
        $this->assertArrayHasKey('taxon__vernacular_name', $first);
        $this->assertArrayHasKey('taxon_rank__rank', $first);
        $this->assertArrayHasKey('taxon_group__external_key', $first);
        $this->assertArrayHasKey('taxon_name__name', $first);
        $this->assertArrayHasKey('grid_square_stats__easting', $first);
        $this->assertArrayHasKey('grid_square_stats__northing', $first);
        $this->assertArrayHasKey('grid_square_stats__lat', $first);
        $this->assertArrayHasKey('grid_square_stats__lon', $first);
        $this->assertArrayHasKey('geographic_regions', $first);
        $this->assertIsArray($first['geographic_regions']);
        $this->assertNotEmpty($first['geographic_regions']);
        $this->assertArrayHasKey('higher_geography_identifier', $first['geographic_regions'][0]);
        $this->assertArrayHasKey('higher_geography', $first['geographic_regions'][0]);
        $this->assertArrayHasKey('location_type', $first['geographic_regions'][0]);
        $this->assertSame(410000, $first['grid_square_stats__easting']);
        $this->assertSame(110000, $first['grid_square_stats__northing']);
        $this->assertSame('50.1234567', (string) $first['grid_square_stats__lat']);
        $this->assertSame('-1.2345678', (string) $first['grid_square_stats__lon']);
    }

    public function testOccurrencesListRejectsInvalidInclude(): void
    {
        $result = $this->get('api/v1/occurrences?include=foo');

        $result->assertStatus(400);
        $result->assertHeader('Content-Type', 'application/problem+json; charset=UTF-8');

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(400, $json['status']);
        $this->assertSame('Invalid include parameter', $json['title']);
    }

    public function testOccurrencesIncludeTaxonMediaRequiresTaxonInclude(): void
    {
        $result = $this->get('api/v1/occurrences?include=taxon-media');

        $result->assertStatus(400);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('Invalid include parameter', $json['title']);
    }

    public function testOccurrencesIncludeTaxonMediaHydratesWhenTaxonIncluded(): void
    {
        $result = $this->get('api/v1/occurrences?include=taxon,taxon-media');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);
        $first = $json['data'][0];

        $this->assertArrayHasKey('taxon_media', $first);
        $this->assertCount(1, $first['taxon_media']);
    }

    public function testOccurrenceShowReturnsNotFoundForBlockedOccurrence(): void
    {
        $result = $this->get('api/v1/occurrences/NBN:BLOCKED001');

        $result->assertStatus(404);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('Resource not found', $json['title']);
    }

    public function testGridSquareStatsListSupportsRegionFilterAndPagination(): void
    {
        $result = $this->get('api/v1/grid-square-stats?higher_geography_identifier[eq]=SH&sort=square&limit=10&offset=0');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(1, $json['meta']['count']);
        $this->assertSame('SU1234', $json['data'][0]['square']);
        $this->assertSame('SH', (string) $json['data'][0]['higher_geography_identifier']);
    }

    public function testGridSquareStatsShowReturnsSingleObject(): void
    {
        $result = $this->get('api/v1/grid-square-stats/11111111-1111-4111-8111-111111111111');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('11111111-1111-4111-8111-111111111111', $json['uuid']);
        $this->assertSame('SH', (string) $json['higher_geography_identifier']);
    }

    public function testGridSquareStatsIncludeGeographicRegionAddsFields(): void
    {
        $result = $this->get('api/v1/grid-square-stats?include=geographic-region');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);
        $first = $json['data'][0];

        $this->assertArrayHasKey('geographic_region__higher_geography', $first);
        $this->assertArrayHasKey('geographic_region__location_type', $first);
    }

    public function testGridSquareStatsRejectsInvalidInclude(): void
    {
        $result = $this->get('api/v1/grid-square-stats?include=taxon');

        $result->assertStatus(400);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('Invalid include parameter', $json['title']);
    }

    public function testTaxonStatsListSupportsTaxonFilterAndExcludesBlockedTaxa(): void
    {
        $result = $this->get(
            'api/v1/taxon-stats?taxon_identifier[eq]=NHMSYS0021054498'
            . '&mean_squares_per_year[gte]=0&mean_occurrences_per_year[gte]=0',
        );

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(1, $json['meta']['count']);
        $this->assertSame('NHMSYS0021054498', $json['data'][0]['taxon_identifier']);
        $this->assertArrayHasKey('frequency_trend', $json['data'][0]);
        $this->assertArrayHasKey('frequency_trend_state', $json['data'][0]);
        $this->assertArrayHasKey('mean_squares_per_year', $json['data'][0]);
        $this->assertArrayHasKey('mean_occurrences_per_year', $json['data'][0]);
    }

    /**
     * Expose nullable occupancy and manual status fields with numeric and status filtering.
     */
    public function testTaxonStatsOccupancyAndRarityFieldsSupportFilteringAndSorting(): void
    {
        db_connect()->table('taxon_stats')->where('id', 1)->update([
            'occupied_square_score' => 4.1234, 'occupied_square_percentage' => 0.6,
            'rarity_status' => 'common', 'rarity_status_comment' => 'Official regional assessment',
            'rarity_status_decision_date' => '2026-01-01',
        ]);
        $result = $this->get('api/v1/taxon-stats?occupied_square_score[lte]=5'
            . '&occupied_square_percentage[lte]=0.6&rarity_status[eq]=common&sort=occupied_square_score');
        $result->assertStatus(200);
        $json = json_decode($result->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $json['meta']['count']);
        $row = $json['data'][0];
        $this->assertSame(4.1234, (float) $row['occupied_square_score']);
        $this->assertSame(0.6, (float) $row['occupied_square_percentage']);
        $this->assertSame('common', $row['rarity_status']);
        $this->assertSame('Official regional assessment', $row['rarity_status_comment']);
        $this->assertSame('2026-01-01', $row['rarity_status_decision_date']);
        $this->get('api/v1/taxon-stats?rarity_status[eq]=rare')->assertStatus(200);
        db_connect()->table('taxon_stats')->where('id', 1)->update(['rarity_status' => null]);
        $unset = $this->get('api/v1/taxon-stats?rarity_status[eq]=null');
        $unset->assertStatus(200);
        $json = json_decode($unset->getJSON(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNull($json['data'][0]['rarity_status']);
    }

    public function testTaxonStatsListSupportsTaxonRankFilter(): void
    {
        $result = $this->get('api/v1/taxon-stats?taxon_rank=species');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(1, $json['meta']['count']);
        $this->assertSame('NHMSYS0021054498', $json['data'][0]['taxon_identifier']);
    }

    /**
     * Expose and filter regional and global key-species decisions through the API.
     */
    public function testTaxonStatsApiExposesAndFiltersRegionalAndGlobalKeySpeciesDecisions(): void
    {
        $db = db_connect();
        $db->table('taxon_stats')->where('id', 1)->update([
            'key_species' => 1,
            'key_species_comment' => 'Regional rationale',
            'key_species_decision_date' => '2026-10-15',
        ]);
        $db->table('taxon_stats')->insert([
            'id' => 3,
            'uuid' => '77777777-7777-4777-8777-777777777777',
            'taxon_id' => 1,
            'geographic_region_id' => null,
            'occurrences_count' => 0,
            'grid_square_count' => 0,
            'first_record_date' => '2026-10-15',
            'last_record_date' => '2026-10-15',
            'first_recorder' => '',
            'last_recorder' => '',
            'first_verified_record_date' => '2026-10-15',
            'last_verified_record_date' => '2026-10-15',
            'first_verified_recorder' => '',
            'last_verified_recorder' => '',
            'key_species' => 1,
            'key_species_comment' => 'Global rationale',
            'key_species_decision_date' => '2026-10-15',
        ]);

        $regionalResult = $this->get(
            'api/v1/taxon-stats?key_species[eq]=1&higher_geography_identifier[eq]=SH',
        );
        $regionalResult->assertStatus(200);
        $regional = json_decode((string) $regionalResult->response()->getBody(), true);
        $this->assertSame(1, $regional['meta']['count']);
        $this->assertSame('Regional rationale', $regional['data'][0]['key_species_comment']);
        $this->assertSame('2026-10-15', $regional['data'][0]['key_species_decision_date']);
        $this->assertSame('yes', $regional['data'][0]['key_species']);

        $mappedYesResult = $this->get(
            'api/v1/taxon-stats?key_species[eq]=yes&higher_geography_identifier[eq]=SH',
        );
        $mappedYesResult->assertStatus(200);
        $mappedYes = json_decode((string) $mappedYesResult->response()->getBody(), true);
        $this->assertSame(1, $mappedYes['meta']['count']);

        $db->table('taxon_stats')->where('id', 1)->update(['key_species' => 0]);
        $notKeyResult = $this->get(
            'api/v1/taxon-stats?key_species[eq]=0&higher_geography_identifier[eq]=SH',
        );
        $notKeyResult->assertStatus(200);
        $notKey = json_decode((string) $notKeyResult->response()->getBody(), true);
        $this->assertSame(1, $notKey['meta']['count']);
        $this->assertSame('no', $notKey['data'][0]['key_species']);

        $mappedNoResult = $this->get(
            'api/v1/taxon-stats?key_species[eq]=no&higher_geography_identifier[eq]=SH',
        );
        $mappedNoResult->assertStatus(200);
        $mappedNo = json_decode((string) $mappedNoResult->response()->getBody(), true);
        $this->assertSame(1, $mappedNo['meta']['count']);

        $db->table('taxon_stats')->where('id', 1)->update(['key_species' => null]);
        $notSetResult = $this->get(
            'api/v1/taxon-stats?key_species[eq]=null&higher_geography_identifier[eq]=SH',
        );
        $notSetResult->assertStatus(200);
        $notSet = json_decode((string) $notSetResult->response()->getBody(), true);
        $this->assertSame(1, $notSet['meta']['count']);
        $this->assertSame('not set', $notSet['data'][0]['key_species']);

        $mappedNotSetResult = $this->get(
            'api/v1/taxon-stats?key_species[eq]=not%20set&higher_geography_identifier[eq]=SH',
        );
        $mappedNotSetResult->assertStatus(200);
        $mappedNotSet = json_decode((string) $mappedNotSetResult->response()->getBody(), true);
        $this->assertSame(1, $mappedNotSet['meta']['count']);

        $showResult = $this->get('api/v1/taxon-stats/33333333-3333-4333-8333-333333333333');
        $showResult->assertStatus(200);
        $show = json_decode((string) $showResult->response()->getBody(), true);
        $this->assertSame('not set', $show['key_species']);

        $db->table('geographic_regions')->where('id', 1)->update([
            'deleted_at' => '2026-10-15 00:00:00',
        ]);

        $globalResult = $this->get(
            'api/v1/taxon-stats?key_species[eq]=1&higher_geography_identifier[eq]=null',
        );
        $globalResult->assertStatus(200);
        $global = json_decode((string) $globalResult->response()->getBody(), true);
        $this->assertSame(1, $global['meta']['count']);
        $this->assertNull($global['data'][0]['higher_geography_identifier']);
        $this->assertSame('Global rationale', $global['data'][0]['key_species_comment']);
        $this->assertSame('2026-10-15', $global['data'][0]['key_species_decision_date']);
        $this->assertSame('yes', $global['data'][0]['key_species']);
    }

    public function testTaxonStatsShowReturnsNotFoundForBlockedTaxonStats(): void
    {
        $result = $this->get('api/v1/taxon-stats/44444444-4444-4444-8444-444444444444');

        $result->assertStatus(404);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('Resource not found', $json['title']);
    }

    public function testTaxonStatsIncludeAddsTaxonAndRegionFields(): void
    {
        $result = $this->get('api/v1/taxon-stats?include=taxon,taxon-rank,taxon-group,geographic-region');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);
        $first = $json['data'][0];

        $this->assertArrayHasKey('taxon__scientific_name', $first);
        $this->assertArrayHasKey('taxon__vernacular_name', $first);
        $this->assertArrayHasKey('taxon_rank__rank', $first);
        $this->assertArrayHasKey('taxon_group__external_key', $first);
        $this->assertArrayHasKey('geographic_region__higher_geography', $first);
    }

    public function testTaxonStatsInvalidIncludeParameter(): void
    {
        // Test including a resource with missing taxon dependency.
        $result = $this->get('api/v1/taxon-stats?include=parent-taxa');

        $result->assertStatus(400);
        $json = json_decode((string) $result->response()->getBody(), true);
        $this->assertSame('Invalid include parameter', $json['title']);
    }

    public function testTaxonStatsIncludeTaxonMediaRequiresTaxonInclude(): void
    {
        $result = $this->get('api/v1/taxon-stats?include=taxon-media');

        $result->assertStatus(400);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('Invalid include parameter', $json['title']);
    }

    public function testTaxonStatsIncludeTaxonMediaHydratesWhenTaxonIncluded(): void
    {
        $result = $this->get('api/v1/taxon-stats?include=taxon,taxon-media');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);
        $first = $json['data'][0];

        $this->assertArrayHasKey('taxon_media', $first);
        $this->assertCount(1, $first['taxon_media']);
    }

    public function testTaxonStatsIncludeParentTaxaAddsParentFields(): void
    {
        $result = $this->get('api/v1/taxon-stats?include=taxon,parent-taxa');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);
        $first = $json['data'][0];

        $this->assertArrayHasKey('family__scientific_name', $first);
        $this->assertArrayHasKey('family__vernacular_name', $first);
        $this->assertSame('Apidae', $first['family__scientific_name']);
    }

    public function testTaxonStatsRejectsInvalidInclude(): void
    {
        $result = $this->get('api/v1/taxon-stats?include=foo');

        $result->assertStatus(400);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('Invalid include parameter', $json['title']);
    }

    public function testTaxonYearStatsListSupportsYearAndRegionFilters(): void
    {
        $result = $this->get('api/v1/taxon-year-stats?year[eq]=2024&higher_geography_identifier[eq]=SH');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(1, $json['meta']['count']);
        $this->assertSame(2024, $json['data'][0]['year']);
        $this->assertSame('SH', (string) $json['data'][0]['higher_geography_identifier']);
    }

    public function testTaxonYearStatsShowReturnsSingleObject(): void
    {
        $result = $this->get('api/v1/taxon-year-stats/55555555-5555-4555-8555-555555555555');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('55555555-5555-4555-8555-555555555555', $json['uuid']);
        $this->assertSame('NHMSYS0021054498', $json['taxon_identifier']);
    }

    public function testTaxonYearStatsIncludeAddsTaxonAndRegionFields(): void
    {
        $result = $this->get('api/v1/taxon-year-stats?include=taxon,taxon-rank,taxon-group,geographic-region');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);
        $first = $json['data'][0];

        $this->assertArrayHasKey('taxon__scientific_name', $first);
        $this->assertArrayHasKey('taxon__vernacular_name', $first);
        $this->assertArrayHasKey('taxon_rank__rank', $first);
        $this->assertArrayHasKey('taxon_group__external_key', $first);
        $this->assertArrayHasKey('geographic_region__higher_geography', $first);
    }

    public function testTaxonYearStatsIncludeParentTaxaAddsParentFields(): void
    {
        $result = $this->get('api/v1/taxon-year-stats?include=taxon,parent-taxa');
        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);
        $first = $json['data'][0];

        $this->assertArrayHasKey('family__scientific_name', $first);
        $this->assertArrayHasKey('family__vernacular_name', $first);
        $this->assertSame('Apidae', $first['family__scientific_name']);
    }

    public function testTaxonYearStatsIncludeTaxonMediaRequiresTaxonInclude(): void
    {
        $result = $this->get('api/v1/taxon-year-stats?include=taxon-media');

        $result->assertStatus(400);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('Invalid include parameter', $json['title']);
    }

    public function testTaxonYearStatsIncludeTaxonMediaHydratesWhenTaxonIncluded(): void
    {
        $result = $this->get('api/v1/taxon-year-stats?include=taxon,taxon-media');

        $result->assertStatus(200);

        $json = json_decode((string) $result->response()->getBody(), true);
        $first = $json['data'][0];

        $this->assertArrayHasKey('taxon_media', $first);
        $this->assertCount(1, $first['taxon_media']);
    }

    public function testTaxonYearStatsRejectsInvalidInclude(): void
    {
        $result = $this->get('api/v1/taxon-year-stats?include=foo');

        $result->assertStatus(400);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('Invalid include parameter', $json['title']);
    }

    public function testInvalidFilterReturnsProblemJson(): void
    {
        $result = $this->get('api/v1/taxon-groups?blocked[eq]=1');

        $result->assertStatus(400);
        $result->assertHeader('Content-Type', 'application/problem+json; charset=UTF-8');

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame(400, $json['status']);
        $this->assertSame('Invalid filter parameter', $json['title']);
    }

    public function testMissingResourceReturnsNotFoundProblem(): void
    {
        $result = $this->get('api/v1/data-sources/UNKNOWN');

        $result->assertStatus(404);

        $json = json_decode((string) $result->response()->getBody(), true);

        $this->assertSame('Resource not found', $json['title']);
    }

    private function seedLookupData(): void
    {
        $db = db_connect();

        $db->table('taxon_media_variants')->emptyTable();
        $db->table('taxon_media')->emptyTable();
        $db->table('taxon_stats')->emptyTable();
        $db->table('taxon_year_stats')->emptyTable();
        $db->table('geographic_regions')->emptyTable();
        $db->table('geographic_regions_occurrences')->emptyTable();
        $db->table('grid_square_stats')->emptyTable();
        $db->table('occurrences')->emptyTable();
        $db->table('recording_schemes')->emptyTable();
        $db->table('taxon_names')->emptyTable();
        $db->table('taxa')->emptyTable();
        $db->table('taxon_groups')->emptyTable();
        $db->table('taxon_ranks')->emptyTable();
        $db->table('data_sources')->emptyTable();

        $now = date('Y-m-d H:i:s');

        $db->table('data_sources')->insertBatch([
            [
                'id' => 1,
                'abbr' => 'NBN',
                'title' => 'NBN Atlas',
                'url' => 'https://nbnatlas.org',
            ],
            [
                'id' => 2,
                'abbr' => 'iRecord',
                'title' => 'iRecord',
                'url' => 'https://irecord.org.uk',
            ],
        ]);

        $db->table('taxon_groups')->insertBatch([
            [
                'id' => 1,
                'title' => 'Bees',
                'friendly' => 'Bee species',
                'external_key' => 'bees',
                'indicia_taxon_group_id' => 10,
                'implied' => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
            [
                'id' => 2,
                'title' => 'Birds',
                'friendly' => 'Bird species',
                'external_key' => 'birds',
                'indicia_taxon_group_id' => 11,
                'implied' => 0,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
        ]);

        $db->table('recording_schemes')->insertBatch([
            [
                'id' => 1,
                'external_key' => 'SCHEME-0001',
                'title' => 'Alpha scheme',
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
            [
                'id' => 2,
                'external_key' => 'SCHEME-0002',
                'title' => 'Beta scheme',
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
        ]);

        $db->table('geographic_regions')->insertBatch([
            [
                'id' => 1,
                'higher_geography_identifier' => 'SH',
                'higher_geography' => 'South Hampshire',
                'location_type' => 'Vice-county',
                'data_source_id' => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
            [
                'id' => 2,
                'higher_geography_identifier' => 13,
                'higher_geography' => 'North Hampshire',
                'location_type' => 'Vice-county',
                'data_source_id' => 2,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
        ]);

        $db->table('taxon_ranks')->insertBatch([
            [
                'id' => 1,
                'rank' => 'Genus',
                'abbr' => 'gen',
                'sort_order' => 1,
                'is_reporting' => 0,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
            [
                'id' => 2,
                'rank' => 'Species',
                'abbr' => 'sp',
                'sort_order' => 2,
                'is_reporting' => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
        ]);

        $db->table('taxa')->insertBatch([
            [
                'id' => 1,
                'taxon_identifier' => 'NHMSYS0021054498',
                'scientific_name_identifier' => 'TVK-001',
                'scientific_name' => 'Bombus terrestris',
                'scientific_name_authorship' => 'Linnaeus, 1758',
                'vernacular_name' => 'Buff-tailed Bumblebee',
                'family_id' => 3,
                'parent_taxon_id' => 3,
                'taxon_group_id' => 1,
                'taxon_rank_id' => 2,
                'id_difficulty' => 2,
                'recording_scheme_id' => 1,
                'gb_red_list' => 'LC',
                'taxon_remarks' => 'Common and widespread.',
                'rarity_group_name' => 'Bees, Wasps and Ants',
                'rarity_category' => 4,
                'blocked' => 0,
                'blocked_reason' => null,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
            [
                'id' => 2,
                'taxon_identifier' => 'NHMSYS0099999999',
                'scientific_name_identifier' => 'TVK-BLOCKED-1',
                'scientific_name' => 'Bombus blockedus',
                'scientific_name_authorship' => null,
                'vernacular_name' => 'Blocked Bee',
                'family_id' => 3,
                'parent_taxon_id' => 3,
                'taxon_group_id' => 1,
                'taxon_rank_id' => 2,
                'id_difficulty' => 3,
                'recording_scheme_id' => 1,
                'gb_red_list' => 'EN',
                'taxon_remarks' => null,
                'rarity_group_name' => 'Bees, Wasps and Ants',
                'rarity_category' => 2,
                'blocked' => 1,
                'blocked_reason' => 'Sensitive record',
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
            [
                'id' => 3,
                'taxon_identifier' => 'NHMSYS0021000001',
                'scientific_name_identifier' => 'TVK-FAMILY-1',
                'scientific_name' => 'Apidae',
                'scientific_name_authorship' => null,
                'vernacular_name' => 'Bees',
                'family_id' => null,
                'parent_taxon_id' => null,
                'taxon_group_id' => 1,
                'taxon_rank_id' => 1,
                'id_difficulty' => 1,
                'recording_scheme_id' => 1,
                'gb_red_list' => null,
                'taxon_remarks' => null,
                'rarity_group_name' => 'Bees, Wasps and Ants',
                'rarity_category' => null,
                'blocked' => 0,
                'blocked_reason' => null,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
        ]);

        $db->table('taxon_names')->insertBatch([
            [
                'id' => 1,
                'uuid' => '3d77f8e7-e2e8-4d74-9d4d-cff4d11130e8',
                'taxon_id' => 1,
                'name' => 'Bombus terrestris',
                'given_name_identifier' => 'TVK-001',
                'accepted' => 1,
                'scientific' => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
            [
                'id' => 2,
                'uuid' => 'f54da6a0-5f0b-4de2-a10a-2693b193f5f2',
                'taxon_id' => 1,
                'name' => 'Buff-tailed Bumblebee',
                'given_name_identifier' => 'TVK-002',
                'accepted' => 1,
                'scientific' => 0,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
            [
                'id' => 3,
                'uuid' => '82cbf7f8-3f42-42ff-82e3-ac39a9402fd0',
                'taxon_id' => 2,
                'name' => 'Bombus blockedus',
                'given_name_identifier' => 'TVK-BLOCKED-1',
                'accepted' => 1,
                'scientific' => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
        ]);

        $db->table('occurrences')->insertBatch([
            [
                'id' => 1,
                'unique_key' => 'NBN:123456789',
                'taxon_id' => 1,
                'taxon_name_id' => 1,
                'from_date' => '2024-05-11',
                'to_date' => '2024-05-11',
                'grid_ref' => 'SU123456',
                'grid_ref_2km' => 'SU15A',
                'locality' => 'Titchfield Haven',
                'recorded_by' => 'J. Smith',
                'identified_by' => 'A. Brown',
                'identification_verification_status' => 'V',
                'sex' => 'female',
                'life_stage' => 'adult',
                'organism_quantity' => '1',
                'data_source_id' => 1,
                'blocked' => 0,
                'blocked_reason' => null,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
            [
                'id' => 2,
                'unique_key' => 'NBN:BLOCKED001',
                'taxon_id' => 1,
                'taxon_name_id' => 2,
                'from_date' => '2024-06-12',
                'to_date' => '2024-06-12',
                'grid_ref' => 'SU654321',
                'grid_ref_2km' => 'SU65B',
                'locality' => 'Blocked Site',
                'recorded_by' => 'D. Block',
                'identified_by' => null,
                'identification_verification_status' => 'C',
                'sex' => null,
                'life_stage' => null,
                'organism_quantity' => '1',
                'data_source_id' => 1,
                'blocked' => 1,
                'blocked_reason' => 'Sensitive occurrence',
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ],
        ]);

        $db->table('geographic_regions_occurrences')->insertBatch([
            [
                'geographic_region_id' => 1,
                'occurrence_id' => 1,
            ],
            [
                'geographic_region_id' => 2,
                'occurrence_id' => 2,
            ],
        ]);

        $db->table('grid_square_stats')->insertBatch([
            [
                'id' => 1,
                'uuid' => '11111111-1111-4111-8111-111111111111',
                'square' => 'SU1234',
                'geographic_region_id' => 1,
                'easting' => 412300,
                'northing' => 112300,
                'lon' => -1.1000000,
                'lat' => 50.1000000,
                'partial' => 0,
                'occurrences_count' => 12,
                'species_count' => 7,
            ],
            [
                'id' => 2,
                'uuid' => '22222222-2222-4222-8222-222222222222',
                'square' => 'SU5678',
                'geographic_region_id' => 2,
                'easting' => 456700,
                'northing' => 156700,
                'lon' => -1.2000000,
                'lat' => 50.2000000,
                'partial' => 1,
                'occurrences_count' => 4,
                'species_count' => 3,
            ],
            [
                'id' => 3,
                'uuid' => '55555555-5555-4555-8555-555555555555',
                'square' => 'SU15A',
                'geographic_region_id' => null,
                'easting' => 410000,
                'northing' => 110000,
                'lon' => -1.2345678,
                'lat' => 50.1234567,
                'partial' => 0,
                'occurrences_count' => 1,
                'species_count' => 1,
            ],
        ]);

        $db->table('taxon_stats')->insertBatch([
            [
                'id' => 1,
                'uuid' => '33333333-3333-4333-8333-333333333333',
                'taxon_id' => 1,
                'geographic_region_id' => 1,
                'occurrences_count' => 20,
                'grid_square_count' => 5,
                'first_record_date' => '2018-01-02',
                'last_record_date' => '2025-06-30',
                'first_recorder' => 'A. Recorder',
                'last_recorder' => 'B. Recorder',
                'first_verified_record_date' => '2018-01-05',
                'last_verified_record_date' => '2025-07-01',
                'first_verified_recorder' => 'V. One',
                'last_verified_recorder' => 'V. Two',
            ],
            [
                'id' => 2,
                'uuid' => '44444444-4444-4444-8444-444444444444',
                'taxon_id' => 2,
                'geographic_region_id' => 2,
                'occurrences_count' => 2,
                'grid_square_count' => 1,
                'first_record_date' => '2022-04-02',
                'last_record_date' => '2024-04-02',
                'first_recorder' => 'Blocked First',
                'last_recorder' => 'Blocked Last',
                'first_verified_record_date' => '2022-04-03',
                'last_verified_record_date' => '2024-04-03',
                'first_verified_recorder' => 'Blocked V1',
                'last_verified_recorder' => 'Blocked V2',
            ],
        ]);

        $db->table('taxon_year_stats')->insertBatch([
            [
                'id' => 1,
                'uuid' => '55555555-5555-4555-8555-555555555555',
                'taxon_id' => 1,
                'geographic_region_id' => 1,
                'year' => 2024,
                'occurrences_count' => 9,
                'grid_square_count' => 3,
            ],
            [
                'id' => 2,
                'uuid' => '66666666-6666-4666-8666-666666666666',
                'taxon_id' => 2,
                'geographic_region_id' => 2,
                'year' => 2024,
                'occurrences_count' => 1,
                'grid_square_count' => 1,
            ],
        ]);

        $db->table('taxon_media')->insert([
            'id' => 1,
            'uuid' => '99999999-9999-4999-8999-999999999999',
            'taxon_id' => 1,
            'original_filename' => 'specimen.jpg',
            'storage_path' => '1/99999999-9999-4999-8999-999999999999/original.jpg',
            'mime_type' => 'image/jpeg',
            'bytes' => 12345,
            'width' => 1200,
            'height' => 900,
            'alt_text' => 'Bombus terrestris specimen',
            'caption' => 'Specimen image',
            'attribution' => 'Recorder',
            'license' => 'CC BY 4.0',
            'sort_order' => 0,
            'is_primary' => 1,
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
        ]);

        $db->table('taxon_media_variants')->insert([
            'id' => 1,
            'taxon_media_id' => 1,
            'variant_key' => 'thumbnail',
            'storage_path' => '1/99999999-9999-4999-8999-999999999999/thumbnail.jpg',
            'mime_type' => 'image/jpeg',
            'bytes' => 2345,
            'width' => 320,
            'height' => 320,
            'created_at' => $now,
        ]);
    }

    private function ensureLookupTables(): void
    {
        $db = db_connect();
        $prefix = $db->getPrefix();

        $db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'data_sources (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            abbr VARCHAR(10) NOT NULL,
            title VARCHAR(100) NOT NULL,
            url VARCHAR(100) NOT NULL
        )');

        $db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'taxon_groups (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title VARCHAR(200) NOT NULL,
            friendly VARCHAR(200) NULL,
            external_key VARCHAR(100) NULL,
            indicia_taxon_group_id INTEGER NOT NULL,
            implied INTEGER NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            deleted_at DATETIME NULL
        )');

        $db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'taxon_ranks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            rank VARCHAR(100) NOT NULL,
            abbr VARCHAR(10) NULL,
            sort_order INTEGER NOT NULL,
            is_reporting INTEGER NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            deleted_at DATETIME NULL
        )');

        $db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'recording_schemes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            external_key VARCHAR(16) NOT NULL,
            title VARCHAR(100) NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            deleted_at DATETIME NULL
        )');

        $db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'geographic_regions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            higher_geography_identifier INTEGER NOT NULL,
            higher_geography VARCHAR(100) NOT NULL,
            location_type VARCHAR(100) NOT NULL,
            data_source_id INTEGER NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            deleted_at DATETIME NULL
        )');

        $db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'taxa (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            taxon_identifier VARCHAR(100) NOT NULL,
            scientific_name_identifier VARCHAR(100) NOT NULL,
            scientific_name VARCHAR(200) NOT NULL,
            scientific_name_authorship VARCHAR(100) NULL,
            vernacular_name VARCHAR(200) NOT NULL,
            family_id INTEGER NULL,
            species_id INTEGER NULL,
            parent_taxon_id INTEGER NULL,
            taxon_rank_id INTEGER NOT NULL,
            taxon_group_id INTEGER NOT NULL,
            id_difficulty INTEGER NULL,
            recording_scheme_id INTEGER NULL,
            gb_red_list TEXT NULL,
            gb_status TEXT NULL,
            gb_red_list_override TEXT NULL,
            gb_status_override TEXT NULL,
            taxon_remarks TEXT NULL,
            rarity_group_name VARCHAR(100) NOT NULL,
            rarity_category INTEGER NULL,
            exclude_from_rarity_calculations INTEGER NOT NULL DEFAULT 0,
            exclude_from_rarity_calculations_comment TEXT NULL,
            blocked INTEGER NOT NULL DEFAULT 0,
            blocked_reason TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            deleted_at DATETIME NULL
        )');

        $db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'taxon_names (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            uuid VARCHAR(36) NOT NULL,
            taxon_id INTEGER NOT NULL,
            name VARCHAR(200) NOT NULL,
            given_name_identifier VARCHAR(100) NOT NULL,
            accepted INTEGER NOT NULL DEFAULT 0,
            scientific INTEGER NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            deleted_at DATETIME NULL
        )');

        $db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'occurrences (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            unique_key VARCHAR(100) NOT NULL,
            taxon_id INTEGER NOT NULL,
            taxon_name_id INTEGER NOT NULL,
            from_date DATE NULL,
            to_date DATE NULL,
            grid_ref VARCHAR(20) NOT NULL,
            grid_ref_2km VARCHAR(5) NOT NULL,
            locality VARCHAR(255) NULL,
            recorded_by VARCHAR(255) NOT NULL,
            identified_by VARCHAR(255) NULL,
            identification_verification_status VARCHAR(2) NOT NULL,
            sex VARCHAR(20) NULL,
            life_stage VARCHAR(20) NULL,
            organism_quantity VARCHAR(20) NULL,
            data_source_id INTEGER NOT NULL,
            blocked INTEGER NOT NULL DEFAULT 0,
            blocked_reason TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            deleted_at DATETIME NULL
        )');

        $db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'geographic_regions_occurrences (
            geographic_region_id INTEGER NOT NULL,
            occurrence_id INTEGER NOT NULL
        )');

        $db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'grid_square_stats (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            uuid VARCHAR(36) NOT NULL,
            square VARCHAR(12) NOT NULL,
            geographic_region_id INTEGER NULL,
            easting INTEGER NOT NULL,
            northing INTEGER NOT NULL,
            lon DECIMAL(10,7) NULL,
            lat DECIMAL(10,7) NULL,
            partial INTEGER NOT NULL DEFAULT 0,
            occurrences_count INTEGER NOT NULL DEFAULT 0,
            species_count INTEGER NOT NULL DEFAULT 0,
            rarity_score DECIMAL(14,6) NULL
        )');

        $db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'taxon_stats (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            uuid VARCHAR(36) NOT NULL,
            taxon_id INTEGER NOT NULL,
            geographic_region_id INTEGER NULL,
            occurrences_count INTEGER NOT NULL DEFAULT 0,
            grid_square_count INTEGER NOT NULL DEFAULT 0,
            frequency_trend INTEGER NULL DEFAULT NULL,
            frequency_trend_state VARCHAR(32) NULL DEFAULT NULL,
            first_record_date DATE NOT NULL,
            last_record_date DATE NOT NULL,
            first_recorder VARCHAR(255) NOT NULL,
            last_recorder VARCHAR(255) NOT NULL,
            first_verified_record_date DATE NOT NULL,
            last_verified_record_date DATE NOT NULL,
            first_verified_recorder VARCHAR(255) NOT NULL,
            last_verified_recorder VARCHAR(255) NOT NULL
        )');
        $taxonStatsColumns = [
            'occupied_square_score' => 'DECIMAL(7,4) NULL',
            'occupied_square_percentage' => 'DECIMAL(7,4) NULL',
            'rarity_status' => 'VARCHAR(6) NULL',
            'rarity_status_comment' => 'TEXT NULL',
            'rarity_status_decision_date' => 'DATE NULL',
            'mean_squares_per_year' => 'DECIMAL(16,4) NOT NULL DEFAULT 0',
            'mean_occurrences_per_year' => 'DECIMAL(16,4) NOT NULL DEFAULT 0',
            'key_species' => 'BOOLEAN NULL DEFAULT NULL',
            'key_species_comment' => 'TEXT NULL DEFAULT NULL',
            'key_species_decision_date' => 'DATE NULL DEFAULT NULL',
        ];
        $existingTaxonStatsColumns = array_map(
            static fn (object $field): string => (string) $field->name,
            $db->getFieldData('taxon_stats'),
        );
        foreach ($taxonStatsColumns as $column => $definition) {
            if (! in_array($column, $existingTaxonStatsColumns, true)) {
                $db->query('ALTER TABLE ' . $prefix . 'taxon_stats ADD COLUMN ' . $column . ' ' . $definition);
            }
        }

        $db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'taxon_year_stats (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            uuid VARCHAR(36) NOT NULL,
            taxon_id INTEGER NOT NULL,
            geographic_region_id INTEGER NULL,
            year INTEGER NOT NULL,
            occurrences_count INTEGER NOT NULL DEFAULT 0,
            grid_square_count INTEGER NOT NULL DEFAULT 0
        )');

        $db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'taxon_media (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            uuid VARCHAR(36) NOT NULL,
            taxon_id INTEGER NOT NULL,
            original_filename VARCHAR(255) NOT NULL,
            storage_path VARCHAR(255) NOT NULL,
            mime_type VARCHAR(100) NOT NULL,
            bytes INTEGER NOT NULL,
            width INTEGER NULL,
            height INTEGER NULL,
            alt_text TEXT NULL,
            caption TEXT NULL,
            attribution VARCHAR(255) NULL,
            license VARCHAR(100) NULL,
            sort_order INTEGER NOT NULL DEFAULT 0,
            is_primary INTEGER NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            deleted_at DATETIME NULL
        )');

        $db->query('CREATE TABLE IF NOT EXISTS ' . $prefix . 'taxon_media_variants (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            taxon_media_id INTEGER NOT NULL,
            variant_key VARCHAR(50) NOT NULL,
            storage_path VARCHAR(255) NOT NULL,
            mime_type VARCHAR(100) NOT NULL,
            bytes INTEGER NOT NULL,
            width INTEGER NULL,
            height INTEGER NULL,
            created_at DATETIME NOT NULL
        )');
    }

    /**
     * All taxon-bearing APIs expose and filter the same inherited species decision.
     */
    public function testRarityExclusionInheritanceAcrossResources(): void
    {
        $db = db_connect();
        $db->table('taxa')->where('id', 1)->update([
            'species_id' => 1,
            'exclude_from_rarity_calculations' => 1,
            'exclude_from_rarity_calculations_comment' => 'Rapid expansion',
        ]);
        $db->table('taxa')->where('id', 3)->update(['species_id' => 1]);
        foreach (['occurrences', 'taxon_names', 'taxon_stats', 'taxon_year_stats'] as $table) {
            $db->table($table)->where('taxon_id', 1)->update(['taxon_id' => 3]);
        }
        foreach (['taxa', 'occurrences', 'taxon-names', 'taxon-stats', 'taxon-year-stats'] as $resource) {
            foreach (['api/v1/', '/api/v1/'] as $path) {
                foreach (['ip:127.0.0.1', 'ip:::1', 'ip:0.0.0.0'] as $identity) {
                    service('throttler')->remove('api_v1_' . sha1($path . $resource . '|' . $identity));
                }
            }
            $field = $resource === 'taxa' ? 'exclude_from_rarity_calculations' : 'taxon__exclude_from_rarity_calculations';
            $query = 'reporting_only=false' . ($resource === 'taxa' ? '' : '&include=taxon');
            $result = $this->get('api/v1/' . $resource . '?' . $query . '&' . $field . '[eq]=true&limit=1');
            $result->assertStatus(200);
            $json = json_decode((string) $result->response()->getBody(), true);
            $this->assertGreaterThan(0, $json['meta']['total'], $resource);
            $this->assertTrue($json['data'][0][$field], $resource);
            $this->assertSame('Rapid expansion', $json['data'][0][$field . '_comment'], $resource);

            $excluded = $this->get('api/v1/' . $resource . '?' . $query . '&' . $field . '=0');
            $excluded->assertStatus(200);
            $this->assertSame(0, json_decode((string) $excluded->response()->getBody(), true)['meta']['total']);
            $this->get('api/v1/' . $resource . '?' . $query . '&' . $field . '=maybe')->assertStatus(400);
            $this->get('api/v1/' . $resource . '?' . $query . '&' . $field . '[contains]=true')->assertStatus(400);
            if ($resource !== 'taxa') {
                $this->get('api/v1/' . $resource . '?' . $field . '=true')->assertStatus(400);
                $plain = $this->get('api/v1/' . $resource . '?reporting_only=false');
                $plain->assertStatus(200);
                $this->assertArrayNotHasKey($field, json_decode((string) $plain->response()->getBody(), true)['data'][0]);
            }
        }
        $show = $this->get('api/v1/taxa/NHMSYS0021000001');
        $show->assertStatus(200);
        $this->assertTrue(json_decode((string) $show->response()->getBody(), true)['exclude_from_rarity_calculations']);
    }

    /**
     * Taxa without a species assignment remain present with an explicit false flag.
     */
    public function testUnassignedTaxaReturnFalseExclusionAndNullComment(): void
    {
        $result = $this->get('api/v1/taxa?reporting_only=false&exclude_from_rarity_calculations=false');
        $result->assertStatus(200);
        $json = json_decode((string) $result->response()->getBody(), true);
        $this->assertSame(2, $json['meta']['total']);
        foreach ($json['data'] as $taxon) {
            $this->assertFalse($taxon['exclude_from_rarity_calculations']);
            $this->assertNull($taxon['exclude_from_rarity_calculations_comment']);
        }
    }
}
