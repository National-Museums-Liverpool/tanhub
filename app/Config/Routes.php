<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Home::index');
$routes->match(['GET', 'POST'], 'update', 'Update::index');
$routes->match(['GET', 'POST'], 'setup-admin-user', 'SetupAdminUser::index');
$routes->get('taxon-groups', 'TaxonGroups::index', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('taxon-groups/(:num)', 'TaxonGroups::details/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->post('taxon-groups/(:num)', 'TaxonGroups::update/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('taxon-ranks', 'TaxonRanks::index', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('taxon-ranks/(:num)', 'TaxonRanks::details/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('taxa', 'Taxa::index', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('taxa/(:num)', 'Taxa::details/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->post('taxa/(:num)', 'Taxa::update/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->post('taxa/(:num)/media', 'Taxa::uploadMedia/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->post('taxa/(:num)/media/update', 'Taxa::updateMedia/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('taxon-media-imports', 'TaxonMediaImports::index', ['filter' => ['session', 'group:admin,manager']]);
$routes->post('taxon-media-imports', 'TaxonMediaImports::store', ['filter' => ['session', 'group:admin,manager', 'csrf']]);
$routes->post('taxon-media-imports/create', 'TaxonMediaImports::create', ['filter' => ['session', 'group:admin,manager', 'csrf']]);
$routes->get('taxon-media-imports/(:segment)/status', 'TaxonMediaImports::status/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('taxon-media-imports/(:segment)/report', 'TaxonMediaImports::report/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->post('taxon-media-imports/(:segment)/files', 'TaxonMediaImports::upload/$1', ['filter' => ['session', 'group:admin,manager', 'csrf']]);
$routes->post('taxon-media-imports/(:segment)/finalize', 'TaxonMediaImports::finalize/$1', ['filter' => ['session', 'group:admin,manager', 'csrf']]);
$routes->post('taxon-media-imports/(:segment)/process', 'TaxonMediaImports::process/$1', ['filter' => ['session', 'group:admin,manager', 'csrf']]);
$routes->post('taxon-media-imports/(:segment)/retry', 'TaxonMediaImports::retry/$1', ['filter' => ['session', 'group:admin,manager', 'csrf']]);
$routes->post('taxon-media-imports/(:segment)/cancel', 'TaxonMediaImports::cancel/$1', ['filter' => ['session', 'group:admin,manager', 'csrf']]);
$routes->get('recording-schemes', 'RecordingSchemes::index', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('recording-schemes/(:num)', 'RecordingSchemes::details/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('geographic-regions', 'GeographicRegions::index', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('geographic-regions/(:num)', 'GeographicRegions::details/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('data-sources', 'DataSources::index', ['filter' => ['session', 'group:admin,manager']]);
$routes->post('data-sources/create', 'DataSources::store', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('data-sources/(:num)', 'DataSources::details/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->post('data-sources/(:num)', 'DataSources::update/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('nbn-providers', 'NbnLookups::index/providers', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('nbn-providers/(:num)', 'NbnLookups::details/providers/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('nbn-resources', 'NbnLookups::index/resources', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('nbn-resources/(:num)', 'NbnLookups::details/resources/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('occurrences', 'Occurrences::index', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('exports', 'Exports::index', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('exports/new', 'Exports::confirm', ['filter' => ['session', 'group:admin,manager']]);
$routes->post('exports', 'Exports::create', ['filter' => ['session', 'group:admin,manager', 'csrf']]);
$routes->get('exports/(:segment)', 'Exports::details/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('exports/(:segment)/status', 'Exports::status/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('exports/(:segment)/download', 'Exports::download/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->post('exports/(:segment)/process', 'Exports::process/$1', ['filter' => ['session', 'group:admin,manager', 'csrf']]);
$routes->post('exports/(:segment)/action', 'Exports::action/$1', ['filter' => ['session', 'group:admin,manager', 'csrf']]);
$routes->get('taxon-search', 'Taxa::lookup', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('occurrences/(:num)', 'Occurrences::details/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->post('occurrences/(:num)', 'Occurrences::update/$1', ['filter' => ['session', 'group:admin,manager']]);
$routes->get('users', 'Users::index', ['filter' => ['session', 'group:admin']]);
$routes->get('users/create', 'Users::create', ['filter' => ['session', 'group:admin']]);
$routes->post('users/create', 'Users::store', ['filter' => ['session', 'group:admin']]);
$routes->get('users/(:num)', 'Users::details/$1', ['filter' => ['session', 'group:admin']]);
$routes->post('users/(:num)', 'Users::update/$1', ['filter' => ['session', 'group:admin']]);
$routes->get('account', 'Account::index', ['filter' => 'session']);
$routes->post('account', 'Account::update', ['filter' => 'session']);
$routes->get('imports', 'Imports::index', ['filter' => ['session', 'group:admin,manager']]);
$routes->post('imports/run', 'Imports::run', ['filter' => ['session', 'group:admin,manager']]);
$routes->post('imports/process', 'Imports::process', ['filter' => ['session', 'group:admin,manager', 'csrf']]);
$routes->post('imports/queue', 'Imports::updateQueue', ['filter' => ['session', 'group:admin,manager', 'csrf']]);
$routes->post('imports/reset', 'Imports::reset', ['filter' => ['session', 'group:admin,manager', 'csrf']]);

$routes->get('taxon-media/(:segment)', 'TaxonMediaFiles::show/$1');
$routes->get('taxon-media/(:segment)/(:segment)', 'TaxonMediaFiles::variant/$1/$2');

$routes->options('api/(:any)', static function () {
    return service('response')->setStatusCode(204);
}, ['filter' => 'cors']);

$routes->group('api/v1', ['filter' => ['cors', 'api-rate-limit']], static function ($routes): void {
	$routes->post('auth/token', 'Api\\V1\\AuthTokens::token');
	$routes->post('auth/token/refresh', 'Api\\V1\\AuthTokens::refresh');
	$routes->post('auth/token/revoke', 'Api\\V1\\AuthTokens::revoke');

	$routes->get('data-sources', 'Api\\V1\\DataSources::index');
	$routes->get('data-sources/(:segment)', 'Api\\V1\\DataSources::show/$1');

	$routes->get('geographic-regions', 'Api\\V1\\GeographicRegions::index');
	$routes->get('geographic-regions/(:segment)', 'Api\\V1\\GeographicRegions::show/$1');

	$routes->get('grid-square-stats', 'Api\\V1\\GridSquareStats::index');
	$routes->get('grid-square-stats/(:segment)', 'Api\\V1\\GridSquareStats::show/$1');

	$routes->get('occurrences', 'Api\\V1\\Occurrences::index');
	$routes->get('occurrences/data-providers', 'Api\\V1\\Occurrences::dataProviders');
	$routes->get('occurrences/data-resources', 'Api\\V1\\Occurrences::dataResources');
	$routes->get('occurrences/(:segment)', 'Api\\V1\\Occurrences::show/$1');

	$routes->get('recording-schemes', 'Api\\V1\\RecordingSchemes::index');
	$routes->get('recording-schemes/(:segment)', 'Api\\V1\\RecordingSchemes::show/$1');

	$routes->get('taxa', 'Api\\V1\\Taxa::index');
	$routes->get('taxa/(:segment)', 'Api\\V1\\Taxa::show/$1');
	$routes->get('taxon-attributes', 'Api\\V1\\TaxonAttributes::index');
	$routes->get('taxon-attributes/(:segment)', 'Api\\V1\\TaxonAttributes::show/$1');
	$routes->get('taxon-attribute-terms', 'Api\\V1\\TaxonAttributeTerms::index');

	$routes->get('taxon-names', 'Api\\V1\\TaxonNames::index');
	$routes->get('taxon-names/(:segment)', 'Api\\V1\\TaxonNames::show/$1');

	$routes->get('taxon-groups', 'Api\\V1\\TaxonGroups::index');
	$routes->get('taxon-groups/(:segment)', 'Api\\V1\\TaxonGroups::show/$1');

	$routes->get('taxon-ranks', 'Api\\V1\\TaxonRanks::index');
	$routes->get('taxon-ranks/(:segment)', 'Api\\V1\\TaxonRanks::show/$1');

	$routes->get('taxon-stats', 'Api\\V1\\TaxonStats::index');
	$routes->get('taxon-stats/(:segment)', 'Api\\V1\\TaxonStats::show/$1');

	$routes->get('taxon-year-stats', 'Api\\V1\\TaxonYearStats::index');
	$routes->get('taxon-year-stats/(:segment)', 'Api\\V1\\TaxonYearStats::show/$1');
});


service('auth')->routes($routes);
