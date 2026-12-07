<?php

namespace App\Services;

use CodeIgniter\Database\BaseBuilder;

/** Defines the shared occurrence attribution joins and export/API field names. */
final class NbnAttribution
{
    public const LABELS = [
        'data_provider_uid' => 'Data provider UID',
        'data_provider_name' => 'Data provider name',
        'data_resource_uid' => 'Data resource UID',
        'data_resource_name' => 'Data resource name',
    ];

    public const PROVIDER_FIELDS = [
        'data_provider_uid' => 'np.uid',
        'data_provider_name' => 'np.name',
    ];

    public const RESOURCE_FIELDS = [
        'data_resource_uid' => 'nr.uid',
        'data_resource_name' => 'nr.name',
    ];

    public const FIELDS = self::PROVIDER_FIELDS + self::RESOURCE_FIELDS
        + ['license' => '(COALESCE(o.license, o.nbn_license))'];

    /**
     * Join the occurrence's independent Atlas resource and provider links.
     *
     * @param BaseBuilder $builder Occurrence query.
     */
    public static function join(BaseBuilder $builder): void
    {
        $builder->join('nbn_resources nr', 'nr.id = o.nbn_resource_id', 'left')
            ->join('nbn_providers np', 'np.id = o.nbn_provider_id', 'left');
    }
}
