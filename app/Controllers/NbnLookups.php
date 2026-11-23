<?php

namespace App\Controllers;

use CodeIgniter\Exceptions\PageNotFoundException;

/** Read-only staff views for the provider and resource identities imported from NBN Atlas. */
class NbnLookups extends BaseController
{
    private const TYPES = [
        'providers' => ['table' => 'nbn_providers', 'path' => 'nbn-providers',
            'title' => 'NBN Data Providers', 'singular' => 'NBN Data Provider'],
        'resources' => ['table' => 'nbn_resources', 'path' => 'nbn-resources',
            'title' => 'NBN Data Resources', 'singular' => 'NBN Data Resource'],
    ];

    /**
     * List one kind of lookup, searchable by UID or name.
     *
     * @param string $type Lookup kind supplied by the staff route.
     * @return string Rendered index.
     */
    public function index(string $type): string
    {
        $lookup = $this->lookup($type);
        $search = $this->request->getGet('q');
        $q = is_string($search) ? trim($search) : '';
        $builder = db_connect()->table($lookup['table'])->select('id, uid, name');
        if ($q !== '') {
            $builder->groupStart()->like('uid', $q)->orLike('name', $q)->groupEnd();
        }

        $pager = service('pager');
        $perPage = 20;
        $pager->store('default', $pager->getCurrentPage(), $perPage, (clone $builder)->countAllResults());
        $rows = $builder->orderBy('name')->orderBy('uid')
            ->get($perPage, ($pager->getCurrentPage() - 1) * $perPage)->getResultArray();

        return $this->renderPage('nbn-lookups/index', [
            'pageTitle' => $lookup['title'],
            'metaDescription' => 'Search the NBN Atlas lookup table by UID or name.',
            'bodyClass' => 'app-shell',
            'lookup' => $lookup,
            'rows' => $rows,
            'q' => $q,
            'pager' => $pager,
        ]);
    }

    /**
     * Show the imported values for a lookup row without edit controls.
     *
     * @param string $type Lookup kind supplied by the staff route.
     * @param int $id Local lookup row ID.
     * @return string Rendered details.
     * @throws PageNotFoundException If the lookup kind or row does not exist.
     */
    public function details(string $type, int $id): string
    {
        $lookup = $this->lookup($type);
        $row = db_connect()->table($lookup['table'])->select('id, uid, name')
            ->where('id', $id)->get()->getRowArray();
        if ($row === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $this->renderPage('nbn-lookups/details', [
            'pageTitle' => $lookup['singular'] . ' details',
            'metaDescription' => 'Read-only values imported from NBN Atlas.',
            'bodyClass' => 'app-shell',
            'lookup' => $lookup,
            'row' => $row,
        ]);
    }

    /**
     * Resolve a lookup kind without accepting arbitrary table names.
     *
     * @param string $type Lookup kind supplied by the staff route.
     * @return array{table: string, path: string, title: string, singular: string} Lookup metadata.
     */
    private function lookup(string $type): array
    {
        return self::TYPES[$type] ?? throw PageNotFoundException::forPageNotFound();
    }
}
