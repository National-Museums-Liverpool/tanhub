<?= $this->extend('layouts/default') ?>

<?= $this->section('content') ?>
<section class="page-section auth-page">
    <div class="mb-4">
        <span class="eyebrow mb-2">Lookups</span>
        <h1 class="section-heading mb-2"><?= esc($page['pageTitle']) ?></h1>
        <p class="section-copy mb-0">Read-only values imported from NBN Atlas.</p>
    </div>
    <div class="auth-card p-3 p-md-4">
        <dl class="row">
            <dt class="col-sm-3">ID</dt>
            <dd class="col-sm-9"><?= esc((string) $page['row']['id']) ?></dd>
            <dt class="col-sm-3">UID</dt>
            <dd class="col-sm-9"><?= esc($page['row']['uid']) ?></dd>
            <dt class="col-sm-3">Name</dt>
            <dd class="col-sm-9"><?= esc($page['row']['name'] ?? '') ?></dd>
        </dl>
        <a class="btn btn-outline-brand" href="<?= esc(site_url($page['lookup']['path']), 'attr') ?>">Back to list</a>
    </div>
</section>
<?= $this->endSection() ?>
