<?= $this->extend('layouts/default') ?>

<?= $this->section('content') ?>
<section class="page-section">
    <div class="auth-card p-4 p-lg-5">
        <div class="mb-4">
            <span class="eyebrow">Lookups</span>
            <h1 class="section-heading mb-0"><?= esc($page['lookup']['title']) ?></h1>
        </div>

        <form class="row g-2 mb-4" method="get" action="<?= esc(site_url($page['lookup']['path']), 'attr') ?>">
            <div class="col-12 col-md-8 col-lg-6">
                <label class="visually-hidden" for="q">Search by UID or name</label>
                <input class="form-control" id="q" name="q" type="search"
                       value="<?= esc($page['q'], 'attr') ?>" placeholder="Search by UID or name">
            </div>
            <div class="col-auto">
                <button class="btn btn-brand" type="submit">Search</button>
            </div>
            <?php if ($page['q'] !== ''): ?>
                <div class="col-auto">
                    <a class="btn btn-outline-secondary" href="<?= esc(site_url($page['lookup']['path']), 'attr') ?>">Clear</a>
                </div>
            <?php endif; ?>
        </form>

        <div class="table-responsive">
            <table class="table table-striped table-hover align-middle">
                <thead>
                    <tr>
                        <th scope="col">UID</th>
                        <th scope="col">Name</th>
                        <th scope="col">Links</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($page['rows'] === []): ?>
                        <tr><td colspan="3" class="text-muted">No matching records found.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($page['rows'] as $row): ?>
                        <tr>
                            <td><?= esc($row['uid']) ?></td>
                            <td><?= esc($row['name'] ?? '') ?></td>
                            <td><a class="btn btn-sm btn-outline-brand" href="<?= esc(site_url($page['lookup']['path'] . '/' . $row['id']), 'attr') ?>">Details</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= $page['pager']->only(['q'])->links() ?>
    </div>
</section>
<?= $this->endSection() ?>
