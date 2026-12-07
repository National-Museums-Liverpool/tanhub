# Import

## Taxon attribute import

Taxon attributes use the existing Indicia taxa import, not a separate Pantheon website request.
Both websites use the same warehouse and species list. Enable the required definitions using
[Taxon attributes configuration](configuration-reference.md#taxon-attributes).

Deploy the updated `indicia-warehouse-module/tanhub/reports/projects/tanhub/taxa.xml` and its
companion `taxon_attributes.xml` first.
Add `projects/tanhub/taxon_attributes.xml` to **allow reports** on the warehouse REST API client
connection used by Tanhub, including when upgrading an existing connection. Uploading the XML alone
does not grant access; without this permission the metadata request fails with HTTP 403.
See [warehouse connection setup](installation.md#6-link-tanhub-to-an-indicia-warehouse).
The taxa report accepts `taxon_attribute_ids` and returns versioned JSON metadata/value arrays.
Controlled terms resolve `int_value` through `cache_termlists_terms`; integer attributes retain
the number.
The adapter verifies requested definitions, types and cardinality before persistence.
The metadata report runs once per taxa batch, independently of taxon pagination, so missing
definitions still fail validation when there are no taxa to import. It is not a new import task.

Values are collected across taxon-list entries sharing the accepted taxon's meaning within the
configured list. Multi-valued attributes retain distinct values. Single-valued attributes retain
one source assignment selected by lowest value-row ID, tolerating conflicting warehouse values.
Selection happens before aggregation, so neither multiplicity nor multiple designations duplicate
emitted taxa or change the taxon offset.

Run local migrations, configure attributes, then restart the taxa import from offset zero.
Its checkpoint includes a configuration fingerprint; changed definitions/cardinality or source
identity cannot silently resume an older partial import. Existing dependencies still apply.
Dry runs validate without changing attribute dictionaries or assignments.

Each taxon and its replacement assignments commit together. Failed rows do not advance the
processed offset. Empty arrays clear configured assignments; missing/invalid report data fails
rather than clearing previously imported values. Only actually retained term identities are
imported; there is no complete-vocabulary import. Disabling an attribute preserves stored data.
Deployments with empty configuration do not require new report fields from an older warehouse.

## Data sources

### iRecord

Tanhub imports iRecord records through the NBN Atlas records service. The NBN copy is used only
until the direct iRecord import claims the same record, which avoids reporting duplicates. See the
ownership rule below for the matching key.

### NBN Atlas

The NBN Atlas adapter imports occurrence records from the public records web service. It does not
require an NBN credential, but the service must be reachable from the Tanhub server.

Occurrence imports from NBN Atlas use the records web service search endpoint:

- `https://records-ws.nbnatlas.org/occurrences/search`

When importing, Tanhub sends `q=*:*` and pages results with `start` and `pageSize`. It adds filters
from the import configuration:

- geographic regions use each group's configured `nbnField` and full NBN names from
  `import.geographicRegions` (`cl254` for VCs, `cl1012` for LRC boundaries)
- the minimum NBN rank is applied as `taxonRankID:[<minimum> TO *]` from
  `import.nbnMinTaxonRankId`
- optional custom NBN clauses are appended from `import.nbnApiFilterQuery`

`import.taxonRanks` controls the taxonomic hierarchy columns available in the local database and
does not itself create an NBN API filter. `import.nbnMinTaxonRankId` controls the lower rank bound
for NBN records.

`import.nbnApiFilterQuery` accepts either a single fq clause such as:

- `kingdom:Animalia`

or an API-style repeated fq fragment such as:

- `fq=kingdom:Animalia&fq=-phylum:Chordata&fq=-order:Lepidoptera`

The adapter excludes records with unresolved assertions server-side using:

- `-(user_assertions:"50005" OR user_assertions:"50006" OR user_assertions:"50001")`

Taxonomy identifiers are mapped as follows:

- `taxonConceptID` -> `taxa.scientific_name_identifier`
- `taxonConceptID` -> `taxon_names.given_name_identifier`

`taxonConceptID` is not matched to `taxa.taxon_identifier`, which stores the UKSI
`organism_key`.

For standard NBN records, `uuid` builds the `NBN:<uuid>` unique key. The NBN `occurrenceID` is
stored separately as `occurrence_id` and is used for the iRecord ownership rule below.

Special iRecord ownership rule for NBN payloads:

- if `occurrenceID` is integer-only, `dataProviderName` is exactly `Biological Records
  Centre`, and `dataResourceName` contains `iRecord` (case-insensitive), then the canonical
  occurrence key is `IREC:<occurrenceID>`
- NBN import inserts or updates this fallback row while its `data_source_id` is NBN
- once iRecord import upserts the same key and sets `data_source_id` to IREC, later NBN copies
  are skipped

### Indicia occurrences API

Occurrence imports from Indicia are fetched from a warehouse REST API endpoint
that proxies Elasticsearch occurrence documents. This importer does not use
Indicia report XML endpoints.

The importer uses these settings from `Config\\Import`:

- `indiciaWarehouseUrl`
- `indiciaOccurrencesEsEndpoint`
- `indiciaProjId`
- `indiciaUsername`
- `indiciaSecret`

Configured taxonomic and geographic filters are applied to occurrence requests
using the same configuration used elsewhere in import:

- `taxonGroups`
- `taxonRanks`
- `geographicRegions`

By default, the Indicia occurrence checkpoint uses `metadata.tracking` so
incremental loads can resume deterministically.

NBN occurrence checkpoints use an `occurrenceID` cursor after the initial page, with legacy
numeric offsets still accepted for a single stream. A new stream starts at `0`. Checkpoints live
in `import_offsets`, never fall back to old run history, and are written only for non-dry-run
imports. Clearing all import offsets therefore restarts population even when run history remains.

### Geography groups and progress

Configure scope at installation using the
[geography JSON contract](configuration-reference.md#geographic-regions).
`geographic_regions`, `grid_square_stats`, and NBN occurrences process one geography group per
bounded invocation. With multiple groups, each has an independent offset/cursor under a child
source key such as `nbn-occurrences:occurrences:local-record-centres`. The existing parent task
completes only after all groups finish. Unfinished groups take priority; subsequent NBN invocations
rotate completed groups so each continues receiving routine imports. A single configured group
uses the existing parent progress key directly.

Indicia occurrences use one request scope and checkpoint, matching any configured type/name
pair. NBN uses a separate filtered stream per group. A record returned by more than one stream
still upserts the same occurrence; geography does not become part of occurrence identity.

Occurrence licences are retained separately for direct Indicia/iRecord data and NBN attribution.
When the same iRecord occurrence is matched through NBN, a non-null direct Indicia licence is
published in preference to the NBN licence. If the direct licence is null, the NBN licence is
used as the fallback. NBN refreshes therefore cannot overwrite an explicit direct licence.

With multiple groups, parent `next_checkpoint` identifies the last attempted group, not a source
cursor. Child rows hold source cursors or lookup offsets. Run history and summaries identify the
active group. Existing top-level task names, queue requests and dependency gates are unchanged.
Do not pass `--since` or a lookup offset override with multiple groups: a single override is
ambiguous and is rejected.

Overlapping regional memberships are intentional. Do not sum regional counts to obtain global
totals. The `partial` grid-square flag describes containment in one region, not uniqueness across
regions.

For an existing installation upgrading to v1.1.0, follow the
[changelog procedure](../CHANGELOG.md#installation-and-upgrade). In particular, restarting imports
does not add new memberships to unchanged occurrence rows: invoke the
[full membership rebuild](../CHANGELOG.md#full-occurrence-region-membership-rebuild) before full
statistics recalculation. No automatic scope reconciliation or backfill workflow is provided.

Avoid importing the same records from iRecord and other Indicia sources unless they can be
matched reliably. For an Atlas copy to match iRecord, the Atlas record must have a numeric
`occurrenceID`, a provider name of `Biological Records Centre`, and a resource name containing
`iRecord`.

### NBN Atlas attribution and backfill

The Atlas occurrence import reads `dataProviderUid`, `dataProviderName`, `dataResourceUid`,
`dataResourceName` and `license`. Where the existing duplicate matcher recognises a shared
record, iRecord owns the occurrence details and Atlas owns these attribution fields, regardless
of import order. Each Atlas update replaces the occurrence's provider, resource and licence.
Null or missing values clear the respective field. Display names reflect the latest supplied
labels for each UID.

The import and backfill reuse provider and resource lookups within each page. A new label for
an already-seen UID is still saved.

Apply the schema migration, then use the following on staging to check coverage before replaying
existing records. Substitute a configured geography group key:

```shell
php spark import:nbn-attribution --group vice-counties --pages 10 --dry-run
php spark import:nbn-attribution --group vice-counties --pages 10
```

Omit `--group` only if exactly one group is configured. Repeat for each group until it reports
**Complete**. The report shows matched and missed records, plus changed occurrence links or
licences for that invocation. Dry runs do not advance progress. Failed pages can be retried;
`--restart` restarts only the selected backfill stream. The replay uses separate
`nbn-attribution:<group>` checkpoints and never inserts occurrences, changes their ownership or
details, resets normal import progress, or rebuilds statistics.

If a run stops on an attribution lookup write error, check the import log for the database
error and retry after fixing it. You do not need to reset the checkpoint.

Before public rollout, check sample Atlas records for all five fields, verify applicable
redistribution and attribution terms (including restricted and merged iRecord records), and
check grouped query and download performance on representative filtered workloads.

## Running the imports using the admin user interface

Sign in as an admin or manager and open **Imports** from the menu. **Run** queues a task and attempts
one batch of the oldest runnable queued work. The default batch limit is 5000 records, configurable
through `Config\Import.defaultLimit`. Without a scheduled runner, use **Process next batch now**
until the task completes. Refreshing the page only displays progress; it does not run a batch.
Where an import requires another import to complete first, the blocking tasks are shown and
processed before the requested task. See [queue controls](./admin-ui.md#imports) for details.

For occurrence imports started from the UI, the runner measures each page's fetch and processing
time. It saves its checkpoint and leaves the task queued if another page is unlikely to fit,
reserving five seconds of the web request budget to finish. It always attempts one page, so an
unusually slow page can still time out. Scheduled and manual CLI imports keep their normal limits.

The dependency rules are shared with the `import:auto` command. A task that is shown as blocked
here is skipped by automation until all its prerequisite tasks are complete. Automatic scheduling
does not bypass these checks when selecting stale statistics or occurrence sources.
Checks include indirect prerequisites, even when an intermediate task is already complete.
For example, restarting `taxa` blocks queued `taxon_year_stats` until taxa finish, even if both
occurrence imports are complete. Their completion flags and checkpoints remain unchanged; they
do not need to be imported again.

The following imports are for simple population of lookup tables and should not need to be run
again after completion:
* `recording_schemes`
* `geographic_regions`
* `grid_square_stats`
* `taxon_groups`
* `taxon_ranks`
* `taxa`
* `taxon_names`

Taxonomy import behaviour:

- `taxon_ranks` marks configured reporting ranks with `is_reporting`.
- `taxa` imports the complete accepted hierarchy rather than filtering out non-reporting ranks.
- `taxa.parent_taxon_id` stores the immediate accepted parent.
- Configured `<rank>_id` columns on `taxa` and `occurrences` store reporting projections. They are
  derived from the nearest configured ancestor using hierarchy logic built into the taxon reports
  used for taxonomy population from Indicia, with explicit exceptions from
  `import.taxonRankMappings` taking precedence.
- Occurrence `taxon_id` remains the exact accepted taxon and is authoritative for exact lookup.

When changing `import.taxonRanks` or `import.taxonRankMappings`, refresh the taxonomy and
occurrence imports and rerun derived statistics so the reporting projections are consistent.

The `grid_square_stats` task populates the `grid_square_stats` with all the 2km grid squares that
intersect your geographic regions. It does not do the actual counting of contained records.
Therefore it can also be completed once and not run again.

### Refreshing GB designations

The taxa report imports all non-deleted designations in `GB Red List` and `GB Status`, including
old and provisional types. It aggregates distinct, nonblank abbreviations per taxon/category
before joining taxa, so multiple designations do not multiply taxonomy rows or disrupt pagination.
The report transports JSON arrays to preserve abbreviation boundaries. The adapter rejects
embedded semicolons, trims, deduplicates and sorts values bytewise, then produces `;`-separated
strings for `taxa.gb_red_list` and `taxa.gb_status`. Empty lists become null.
Persistence rejects invalid UTF-8, NULLs or lists exceeding 65,535 bytes rather than truncate values.
Errors stop the batch and are reported through the existing import logs/run status.
If either designation column is absent, importing fails with an instruction to update the warehouse
report rather than silently clearing stored values.

Taxonomy refreshes update only the imported designation fields. They preserve
`gb_red_list_override` and `gb_status_override`, which managers/admins edit on each taxon's details
page. A non-blank override takes precedence in API reads, filtering/sorting, the staff checklist
and new exports. Clearing it restores the latest imported value. Overrides are exact-taxon
decisions and do not affect rarity calculations.

Apply the override migration before deploying code that reads these columns. It adds nullable
TEXT fields without populating them. Manual population should use the same canonical,
distinct, bytewise-sorted semicolon-list format as imports; NULL, empty and ASCII whitespace-only
overrides fall back to source values. CSV loading, identifier matching and population queries are
manual administration tasks, not part of the importer.

To upgrade an existing deployment:

1. Stop scheduled imports, wait for active imports/exports to finish, and back up the database.
2. Coordinate updating the application and the warehouse copy of
   `reports/projects/tanhub/taxa.xml` from the supplied warehouse module. The new report contract
   is intentionally incompatible with the old importer.
3. Run `php spark migrate --all`, or sign in as an admin, visit `/update` in the browser and click
   **Run updates**. Existing conservation values are preserved as `gb_red_list`; `gb_status`
   starts null. SQLite must be version 3.35 or later.
4. Restart the taxonomy refresh explicitly from the beginning. For a browser-only alternative to
   steps 4 and 5, follow [the UI instructions below](#browser-alternative-without-spark):

   ```bash
   php spark import:indicia --source indicia --entity taxa --offset 0 --limit 1000
   ```

5. Repeat that command without `--offset 0` to continue from the stored offset until `Has more`
   is `no`. Check each batch for errors. Reimports upsert existing taxa and clear statuses that
   disappear from the source; they do not append values to old lists.
6. Verify taxa with multiple values, either category alone and neither category. Compare taxon
   counts and API pagination, check both admin/CSV columns, and update API clients to the new names.
7. Resume scheduled imports. The existing taxonomy orchestration marks `taxon_stats` incomplete
   after updates, so allow the normal derived-statistics task to run. Designations themselves do
   not affect rarity calculations and do not require an occurrence reimport.

#### Browser alternative without Spark

Complete the deployment and backup steps above first, and apply pending migrations through
`/update` using **Run updates**. Then replace the command-line import steps with:

1. Sign in as an admin or manager and open **Imports** (`/imports`).
2. Find **taxa**, source **Indicia**, in the taxonomy section. If it already has a waiting or
   failed request, use **Remove from queue** for that request before restarting. Wait for running
   imports to finish; a running request cannot be removed.
3. Click **Restart** on the taxa row. This resets its saved offset to zero and marks it incomplete
   without deleting existing taxa. Restart alone does not run the import.
4. Click **Run** on the taxa row. This queues the refresh and attempts one batch. Other older
   requests or incomplete prerequisites may be processed first; check the queue and result message.
5. Click **Process next batch now** repeatedly until the taxa row shows **Complete: Yes** and its
   request leaves the queue. Each click runs one batch; simply refreshing or leaving the page open
   does not continue the import. Do not click **Restart** again between batches.
6. Check each result for errors. If the request fails, correct the reported problem, then click
   **Retry** and continue processing batches from the saved offset.
7. Verify the refreshed values as described above. Without a scheduled runner, also click **Run**
   for **taxon_stats** in the report-stats section and use **Process next batch now** until it and
   any required prerequisites complete. Taxonomy updates mark these statistics incomplete.

No shell or cron runner is required for this manual workflow, but the hosting provider's PHP
request time and resource limits still apply.

API equality and `in` filters match whole lists, not individual abbreviations; see
[GB designation lists](./api.md#gb-designation-lists).

The 2 `occurrences` imports are for importing data from the NBN Atlas and Indicia and can be
initially run to completion, then periodically run afterwards to pick up updates and new records.
It can be run from the command-line or from cron if you want to automate this as a background
process (see below).

The remaining stats related imports are for processing the already collected internal data for
reporting outputs, e.g. count occurrence data per grid square or year. They should be run after
any modification of the occurrence data using the `occurrences` imports.

The `taxon_stats` task processes configured reporting ranks and the exact non-reporting taxa in
small, resumable chunks. It stops at its configured runtime budget, which is capped below PHP's
execution limit when PHP has a limit. Its checkpoint stores both the current projection and the
last taxon ID processed, so repeated UI or automatic invocations continue from the last saved
chunk. Existing numeric checkpoints resume at the start of their saved projection.

The admin Imports page queue holds explicit requests until completion or removal. Scheduled
`php spark import:auto` invocations process these requests before routine automatic work. Each
invocation runs one batch and leaves a request queued if more work remains. Prerequisites are
processed first. Failed requests remain visible for explicit retry rather than automatic retries.
For execution history, status, and run summaries, use the `import_runs` table.

**Run** adds a request and attempts one queued batch immediately. When another import is
running, the request waits for a later scheduled invocation. **Process next batch now** processes
existing requests without adding another task, including on installations without a scheduler.
Refreshing the page never processes requests.

The admin page runs imports synchronously in the web request. For large Indicia occurrence imports,
prefer `php spark import:occurrences --source indicia` or the scheduled `import:auto` command so
the work is not limited by browser, PHP, or web-server request timeouts. If execution is
interrupted,
the next non-dry-run scheduled or manual queue operation recovers abandoned requests after
acquiring the exclusive import lock. Unfinished executions are marked failed for **Retry** from
the saved checkpoint; successful runs are reconciled with their persisted completion state.
Recovery no longer uses the legacy `import.uiTaskStaleAfter` timeout.

## Running the import using CodeIgniter Spark commands

You may prefer to use command-line Spark commands to run the import, which can be useful for script
automation or running imports via Cron.

### Initial Indicia setup

For a new installation, run the automatic task repeatedly. Each invocation runs
one bounded import batch or one report-stat task, then the next invocation selects
the next task from the current progress state:

```bash
$ php spark import:auto
```

Repeat the command until the initial lookup and taxonomy tasks report completion. Then keep it on
a schedule to import new occurrences and refresh derived statistics. Each successful run reports
its task and whether more work remains, which helps identify a stalled task.

After servicing queued admin requests and their prerequisites, the automatic task uses this order
until the initial imports are complete:

1. recording schemes
2. geographic regions
3. grid square stats
4. taxon groups
5. taxon ranks
6. taxa
7. taxon names

After the initial imports, unfinished taxon-statistics dependency chains take priority.
For example, `taxon_year_stats` requires both occurrence imports, and `taxon_stats` requires
`taxon_year_stats` and both occurrence imports. Automation advances unfinished prerequisites
before the dependent report task.

Otherwise, report tasks are selected according to the configured number of successful occurrence
runs since the last derived run. The least recently successful eligible report task wins, with a
task that has never succeeded considered due immediately. Between report runs, automation selects
the least recently successful occurrence source. See the import cadence settings in the
[configuration reference](configuration-reference.md).

A failed admin request pauses automatic execution of that task until it is retried or removed.
Failures in its prerequisites can also pause dependent automatic work. A dry run leaves queue
state unchanged.

If refreshing an import from the beginning, use the appropriate `--since=0` or `--offset=0`
override and clear the relevant `import_offsets` rows. Existing `import_runs` history may provide
backward-compatible occurrence checkpoints when no offset row exists, so use the explicit
override when restarting a source deliberately.
The individual commands remain available for targeted imports and troubleshooting:

```bash
$ php spark import:indicia --source indicia --entity recording_schemes
$ php spark import:indicia --source indicia --entity geographic_regions
$ php spark import:indicia --source indicia --entity grid_square_stats
$ php spark import:indicia --source indicia --entity taxon_groups
$ php spark import:indicia --source indicia --entity taxon_ranks
$ php spark import:indicia --source indicia --entity taxa
$ php spark import:indicia --source indicia --entity taxon_names
$ php spark import:indicia --source indicia --entity occurrences
$ php spark import:indicia --source nbn --entity occurrences
```

Repeat an individual command until it returns `Has more: no`.

Mandatory parameters:
- `--source indicia` to specify the type of server that will provide import
  data. Currently only supports indicia, or nbn for occurrences.
- `--entity n` - set to the name of the entity that you want to import, as per
  the examples above.

Optional parameters:
- `--dry-run` to fetch data but not load it into tanhub.
- `--limit n` to override the default limit of 5000 records per fetch.
- `--offset n` to override the offset

The default entity-import limit is configured by `Config\Import.defaultLimit` and defaults to
`5000`. Entity imports store their numeric progress in `import_offsets.next_offset` using keys such
as `indicia-taxonomy:taxa`.

### Occurrence imports

Import occurrences from either source:

```bash
$ php spark import:occurrences --source indicia --page-size 500 --limit 5000
$ php spark import:occurrences --source nbn --page-size 500 --limit 5000
```

Occurrence checkpoints are tracked in `import_offsets` using source keys in the form
`<source>-occurrences:occurrences` (for example `indicia-occurrences:occurrences`).

The stored occurrence checkpoint is in `import_offsets.next_checkpoint`. Indicia uses the source
record checkpoint (`metadata.tracking` by default), while NBN uses the Atlas numeric `start` offset.
Successful, failed, and interrupted non-dry-run imports preserve the latest checkpoint so a later
run can continue from the last processed point. Completion is tracked separately in
`import_offsets.is_complete`.

Optional parameters:

- `--dry-run` fetch and validate records without writing to `occurrences`.
- `--since` override source checkpoint for a run.

The occurrence defaults are `Config\Import.defaultLimit = 5000`,
`Config\Import.defaultPageSize = 200`, and `Config\Import.httpTimeout = 30` seconds. The command
options override these values for the current run only.

Occurrences with low geospatial precision are not imported. The default is to drop occurrences
with coordinate uncertainty greater than `10,000` metres. This can be configured with
`Config\Import.maximumCoordinateUncertaintyInMeters` in `.env`; set it to `0` to disable the
restriction. The setting is applied to the Indicia occurrence request. Coordinate-based
grid-reference generation uses each record's own uncertainty value.

#### Grid reference handling for occurrence imports

When a source record has `grid_ref_system` set to a non-OSGB value, Tanhub
regenerates `grid_ref` from the supplied latitude and longitude.

The conversion flow is:

1. read latitude/longitude as EPSG:4326 (WGS84)
2. project to EPSG:27700 (OSGB1936 / British National Grid)
3. choose a square size from coordinate uncertainty in metres
4. format an OSGB `grid_ref` at that precision

The selected square size is the smallest supported size that is greater than or equal to the
uncertainty, using:

- `1`
- `10`
- `100`
- `1000`
- `2000`
- `10000`
- `100000`

If uncertainty is missing or invalid, import falls back to `2000`.

For `2000`, the generated `grid_ref` uses DINTY tetrad format.

If a non-OSGB record cannot be converted (for example, missing or invalid coordinates), it is
skipped.

OSGB source records (`OSGB`, `OSGB1936`, `EPSG:27700`) continue to use the supplied `grid_ref`.

### Derived grid square stats counts

After both occurrence imports complete, run the derived counts task to populate
`grid_square_stats.occurrences_count`, `grid_square_stats.species_count` and
`grid_square_stats.rarity_score`:

```bash
$ php spark stats:grid-square-stats
```

Optional parameters:

- `--dry-run` compute aggregates without writing updates.
- `--restart` reset stored counts and restart the full population.

The task:

- counts active occurrences per grid square and geographic region
- counts distinct `taxa.species_id` values per grid square and geographic region
- calculates `rarity_score` from active gridded occurrences only
- treats species with `<= 100` active gridded records as qualifying rare species
- adds `(100 / total active gridded records for the species)` for each qualifying
  occurrence into the grid square and region where that occurrence falls
- stores the total as a decimal score, so split distributions retain fractional values

Species with `taxa.exclude_from_rarity_calculations = 1` contribute nothing to `rarity_score`,
including records against subspecies or other taxa assigned to that species. Their records still
contribute to `occurrences_count` and `species_count`. The flag also affects
[taxon rarity categories](#derived-taxon-rarity-categories).

### Derived taxon rarity categories

After taxa and occurrence imports, run the derived rarity task to populate
`taxa.rarity_category` within each `rarity_group_name`:

```bash
$ php spark stats:taxon-rarity
```

The task:

- groups taxa by `rarity_group_name`
- counts active occurrences per taxon (`occurrences.deleted_at IS NULL` and
  `occurrences.blocked = 0`) within the configured recent history window
- counts distinct 2km grid squares from those same occurrences using `occurrences.grid_ref_2km`
- converts each metric to a percentile within the rarity group:
  `100 * (RANK - 1) / (group size - 1)`, where `RANK - 1` is the number of species
  with a strictly lower count
- combines the percentiles as a weighted average using `rarity.gridSquareWeight`
  and `rarity.occurrenceWeight`, divided by their sum
- assigns categories directly from that score: below 20 is `1` (Extremely rare),
  20 to below 40 is `2` (Rare), 40 to below 60 is `3` (Scarce), 60 to below 80 is
  `4` (Frequent), and 80 to 100 is `5` (Common)

Equal counts share a percentile, and equal combined scores always share a category;
taxon identifiers do not break ties. Percentiles use rank gaps rather than dense ranks so
the number of distinct values cannot distort the relative metric weights. Categories are
fixed score bands, not quotas: a group need not contain species in every category.
The combined score is rounded to 12 decimal places before applying the bands, preventing
floating-point noise from moving an exact boundary into the lower category.
A singleton scores zero and retains category `1`; an all-tied group also scores zero.

`rarity.historyYears` defaults to 50 calendar years, including the current year through today
in the application's timezone. For example, a run on 12 November 2026 includes start dates
from 1 January 1977 to 12 November 2026, inclusive. A value of 1 includes only the current year
through today. The window advances each January, preventing historical abundance from
inflating present-day categories.

Both counts require `occurrences.from_date` within that window. Undated and future-starting
records are excluded. Date ranges qualify by their start date, not overlap: a range starting
before the cutoff is excluded even if its end date falls inside the window. No end-date
restriction is applied. Active, dated records without usable grid references still contribute
to occurrence counts, but not square counts.

The population includes active, non-excluded species (`taxa.species_id = taxa.id`) in a
non-empty rarity group with at least one qualifying occurrence in the window. Species without
qualifying occurrences are excluded from both percentile populations and have `rarity_category`
set to `NULL`, even if an earlier run assigned a category. This includes historical-only taxa;
absence of recent data does not establish a rarity category. Otherwise, a large unrecorded
species list would inflate the apparent commonness of recorded species. Species with qualifying
occurrences but no mapped squares remain eligible; their square count is zero.

Counts are recalculated from occurrences, not read from `taxon_stats`.
The all-time `taxon_stats` counts and `occupied_square_score` are unchanged by this window.
Although `occupied_square_score` uses the same rank-gap formula, it also excludes zero-square
species and uses 50 for a singleton, so it is not interchangeable with this calculation.

For example, square and occurrence percentiles of 36 and 50 give a score of 43 with equal
weights, producing category `3`. These categories describe relative recording frequency in
the chosen rarity group, not an absolute conservation status. A mixed `Unassigned` group
can still compare species with different recording patterns.

After deploying this scoring change, run `php spark stats:taxon-rarity` to replace stored
categories; existing values do not change until the task runs successfully.
Rerun after changing `rarity.historyYears` and as the calendar window advances.
Alternatively, reset and run the taxon rarity task in the imports UI. One successful run processes
the whole population; it is not paginated. The UI reset resets task progress, not stored categories.
The fetched count includes unrecorded species checked for category cleanup and excluded species
whose old categories need clearing, so it is not a count of the species used in the percentiles.
The updated count includes categories cleared to `NULL` and excludes unchanged values.

Species with `taxa.exclude_from_rarity_calculations = 1` are omitted from both metric rankings
and have `rarity_category` set to `NULL`. Remaining species are ranked without them, so their
categories can change too. Records against descendants of an excluded species do not contribute
to the rankings. Removing the exclusion lets the species rejoin its group on recalculation.

Either flag transition requests background refreshes of both taxon rarity categories and
[grid-square rarity scores](#derived-grid-square-stats-counts). Stored values change after each
task succeeds; rationale-only edits do not request recalculation.

Optional parameters:

- `--dry-run` compute rarity categories without writing updates.
- `--restart` reset rarity categories and restart the full population.

Configuration:

- `rarity.historyYears` controls the number of calendar years, including the current year.
  It must be a positive integer no greater than the current calendar year; default `50`.
- `rarity.gridSquareWeight` controls the contribution from unique 2km squares.
- `rarity.occurrenceWeight` controls the contribution from total active occurrences.

Weights must be finite and non-negative, and their sum must be positive and finite.
A zero weight disables that metric. Invalid weights fail the task without writing categories.

Example `env` overrides:

```dotenv
rarity.historyYears = 50
rarity.gridSquareWeight = 1.0
rarity.occurrenceWeight = 1.0
```

### Derived taxon year stats

After occurrence imports complete, run:

```bash
$ php spark stats:taxon-year-stats
```

Optional parameters:

- `--dry-run` compute taxon year stats without writing updates.
- `--restart` clear live and staged yearly stats and restart the full population.

The task:

- counts active occurrences per taxon and year globally and by geographic
  region
- counts distinct active 2km grid squares per taxon and year globally and by
  region
- includes the configured completed calendar years before the current year
- stores only observed taxon, scope, and year combinations; trend analysis
  zero-fills missing years in its bounded analysis window
- processes the rebuild in resumable year batches and publishes the staged
  result atomically

### Derived taxon stats

After occurrence imports complete, run:

```bash
$ php spark stats:taxon-stats
```

Optional parameters:

- `--dry-run` compute results without writing updates.
- `--restart` clear taxon stats and restart the full population.

The task:

- counts active occurrences per taxon globally and by geographic region
- counts distinct active 2km grid squares per taxon globally and by region
- stores first and last record date and recorder per scope
- stores first and last verified record date and recorder where
  `identification_verification_status` starts with `V`
- calculates species `occupied_square_score` within each rarity group and scope, and
  `occupied_square_percentage` against all mapped squares, including unrecorded and partial squares
- preserves manually maintained key-species and common/rare decisions through rebuilds and restarts

Occupied-square scores use SQL-style percent-rank (0 to 100), with equal counts tied and a
singleton scoring 50. Only species with positive square counts and a non-empty rarity group enter
rankings. Percentages are independent of rarity groups; global mapped coverage deduplicates
overlapping regions. Both use `taxonOccupancy.historyYears` (default `50`), independently of
`rarity.historyYears` and the frequency-trend window. Only active occurrences starting between
1 January of the first calendar year and today qualify; undated and future-starting records
are excluded, as are date ranges starting before the cutoff. Squares recorded in multiple
years count once per scope. Species without qualifying occurrences have both measurements
cleared to `NULL`; qualifying ungridded records give a zero percentage when coverage exists.
All-time occurrence and square counts remain unchanged. After changing this setting or as the
calendar window advances, run `php spark stats:taxon-stats --restart` to refresh stored values. See
[the schema contract](database.md#taxon_stats) for null values, ties and decision lifecycles.

Mapped-square imports must finish before this task. Taxonomy, geographic-region and mapped-square
imports invalidate taxon statistics so denominator and group changes refresh existing rows.
Full rebuilds publish occupancy measurements after the final aggregate chunk; incremental batches
refresh all peer scores before acknowledging dirty scopes. Missing mapped coverage logs a warning
and leaves percentages NULL. If an occupied-square count exceeds mapped coverage, the task fails
and remains retryable; correct the coverage or source data before rerunning it.

### Restarting derived statistics

Each derived statistics command supports `--restart`. Run it once to clear the
service's stored output and progress state, then keep running the command normally until it
reports that no more work remains. Do not add `--restart` to a recurring cron command, because it
would clear the output on every invocation.

```bash
$ php spark stats:grid-square-stats --restart
$ php spark stats:taxon-rarity --restart
$ php spark stats:taxon-year-stats --restart
$ php spark stats:taxon-stats --restart
```

On a shared server without `php spark` access, run the equivalent SQL while imports are stopped.
These statements assume the default, unprefixed table names. Add the configured database table
prefix where required.

Reset grid-square counts:

```sql
UPDATE grid_square_stats
SET occurrences_count = 0, species_count = 0, rarity_score = 0;
DELETE FROM import_offsets
WHERE source_key = 'derived-stats:grid_square_stats_counts';
```

Reset taxon rarity categories:

```sql
UPDATE taxa SET rarity_category = NULL;
DELETE FROM import_offsets
WHERE source_key = 'derived-stats:taxon_rarity';
```

Reset taxon year statistics, including the staging table:

```sql
DELETE FROM taxon_year_stats;
DELETE FROM taxon_year_stats_build;
DELETE FROM import_offsets
WHERE source_key = 'derived-stats:taxon_year_stats';
```

Reset taxon statistics and its dirty-scope queue (destructive to curated decisions):

Prefer `php spark stats:taxon-stats --restart`, which preserves manually maintained key-species
and rarity decisions. The SQL below deletes those decisions as well as calculated values.

```sql
DELETE FROM taxon_stats;
DELETE FROM stats_dirty_scopes WHERE stat_type = 'taxon';
DELETE FROM import_offsets
WHERE source_key = 'derived-stats:taxon_stats';
```

After the SQL reset, run the corresponding command without `--restart` until it reports that the
task is complete. The taxon-year task must complete before the taxon-stats task so frequency
trends have their source data.

Occurrence inserts and statistics-relevant updates enqueue deduplicated dirty scopes for the
affected exact taxon, configured reporting taxa, year, and geographic regions only after both
occurrence imports are complete. The initial statistics rebuild already covers changes made during
the initial imports, so collecting those scopes would repeat unnecessary work. Old scopes are
queued before an update and current region scopes after geographic membership reassignment, so
taxon moves, date changes, and region changes remove stale aggregates as well as adding new ones.
Identical occurrence replays do not enqueue work. A completed full `taxon_stats` rebuild clears
pending taxon scopes because it has recomputed the whole table. Subsequent incremental runs keep
the task complete while processing dirty scopes; a scope batch remains queued until its aggregates
and whole-rank frequency trends have both refreshed successfully.

The base `taxon_stats` task uses the same dirty queue where possible. Frequency trends remain
calculated with the existing whole-rank dense-ranking routine; this is intentionally conservative
because a single scope change can alter the relative score of every taxon in that rank and region.
Trend updates are written in batches while preserving the existing trend behavior.

### Derived taxon frequency trends

The taxon stats task also calculates `frequency_trend` for rows at every configured reporting
taxonomic level. It uses sparse annual statistics and zero-fills missing years in the configured
recent analysis window. Non-reporting taxa contribute through the configured reporting projections.

For each reporting taxon, globally and independently within each geographic region, the task:

- calculates an exponentially recent-year-weighted least-squares slope for annual occupied 2km
  squares
- calculates an exponentially recent-year-weighted least-squares slope for annual occurrence
  records
- ranks each slope from lowest to highest using dense ranks, so equal slopes share a rank
- combines the ranks using `taxonFrequencyTrend.gridSquareWeight` and
  `taxonFrequencyTrend.occurrenceWeight`
- uses the weighted signed slopes to determine whether a species is increasing, decreasing,
  or stable
- requires data in at least `taxonFrequencyTrend.minimumOccupiedYears` years and a weighted
  coefficient of determination of at least `taxonFrequencyTrend.minimumRSquared`
- classifies sparse series below the occupied-year threshold as `insufficient_data`, noisy series
  below the fit threshold as `unclear`, and slopes within `taxonFrequencyTrend.slopeTolerance` of
  zero as `stable`
- assigns stable species `50`, leaves insufficient or unclear species `NULL`, distributes decreasing
  species from `0` to `50`, and distributes increasing species from `50` to `100`
- preserves equal combined ranks as equal trend values

The most declining taxon in a rank and scope receives `0`, and the most increasing receives `100`.
Non-reporting rows remain `NULL`. If all taxa in a rank and scope are stable, they all receive `50`.
The classification is also exposed as `frequency_trend_state`.
For API consumers reviewing a particular level, filtering with `taxon_rank=species` (or another
rank) is recommended rather than comparing scores across ranks.
The task must run after `taxon_year_stats`, which must run after both occurrence imports.

### Verify derived counts

After running `php spark stats:grid-square-stats`, you can verify that stored
counts and rarity scores match the expected aggregate values using the
following SQL.

Expected counts from active occurrences:

```sql
SELECT
  UPPER(o.grid_ref_2km) AS square,
  gro.geographic_region_id,
  COUNT(*) AS expected_occurrences_count,
  COUNT(DISTINCT t.species_id) AS expected_species_count
FROM occurrences o
INNER JOIN geographic_regions_occurrences gro
  ON gro.occurrence_id = o.id
INNER JOIN taxa t
  ON t.id = o.taxon_id
WHERE o.deleted_at IS NULL
  AND o.blocked = 0
  AND o.grid_ref_2km IS NOT NULL
  AND TRIM(o.grid_ref_2km) <> ''
GROUP BY UPPER(o.grid_ref_2km), gro.geographic_region_id
ORDER BY square, gro.geographic_region_id;
```

Rows where stored counts differ from expected counts:

```sql
SELECT
  gss.square,
  gss.geographic_region_id,
  gss.occurrences_count AS stored_occurrences_count,
  COALESCE(exp.expected_occurrences_count, 0) AS expected_occurrences_count,
  gss.species_count AS stored_species_count,
  COALESCE(exp.expected_species_count, 0) AS expected_species_count
FROM grid_square_stats gss
LEFT JOIN (
  SELECT
    UPPER(o.grid_ref_2km) AS square,
    gro.geographic_region_id,
    COUNT(*) AS expected_occurrences_count,
    COUNT(DISTINCT t.species_id) AS expected_species_count
  FROM occurrences o
  INNER JOIN geographic_regions_occurrences gro
    ON gro.occurrence_id = o.id
  INNER JOIN taxa t
    ON t.id = o.taxon_id
  WHERE o.deleted_at IS NULL
    AND o.blocked = 0
    AND o.grid_ref_2km IS NOT NULL
    AND TRIM(o.grid_ref_2km) <> ''
  GROUP BY UPPER(o.grid_ref_2km), gro.geographic_region_id
) exp
  ON exp.square = gss.square
  AND exp.geographic_region_id = gss.geographic_region_id
WHERE gss.occurrences_count <> COALESCE(exp.expected_occurrences_count, 0)
  OR gss.species_count <> COALESCE(exp.expected_species_count, 0)
ORDER BY gss.square, gss.geographic_region_id;
```

Expected rarity scores from active gridded occurrences:

```sql
SELECT
  square_species.square,
  square_species.geographic_region_id,
  ROUND(
    SUM((100.0 / species_totals.total_records) * square_species.square_occurrences_count),
    4
  ) AS expected_rarity_score
FROM (
  SELECT
    UPPER(o.grid_ref_2km) AS square,
    gro.geographic_region_id,
    t.species_id,
    COUNT(*) AS square_occurrences_count
  FROM occurrences o
  INNER JOIN geographic_regions_occurrences gro
    ON gro.occurrence_id = o.id
  INNER JOIN taxa t
    ON t.id = o.taxon_id
  WHERE o.deleted_at IS NULL
    AND o.blocked = 0
    AND o.grid_ref_2km IS NOT NULL
    AND TRIM(o.grid_ref_2km) <> ''
    AND t.species_id IS NOT NULL
  GROUP BY UPPER(o.grid_ref_2km), gro.geographic_region_id, t.species_id
) square_species
INNER JOIN (
  SELECT
    t.species_id,
    COUNT(*) AS total_records
  FROM occurrences o
  INNER JOIN taxa t
    ON t.id = o.taxon_id
  WHERE o.deleted_at IS NULL
    AND o.blocked = 0
    AND o.grid_ref_2km IS NOT NULL
    AND TRIM(o.grid_ref_2km) <> ''
    AND t.species_id IS NOT NULL
  GROUP BY t.species_id
  HAVING COUNT(*) <= 100
) species_totals
  ON species_totals.species_id = square_species.species_id
GROUP BY square_species.square, square_species.geographic_region_id
ORDER BY square_species.square, square_species.geographic_region_id;
```

Rows where stored rarity scores differ from expected rarity scores:

```sql
SELECT
  gss.square,
  gss.geographic_region_id,
  COALESCE(gss.rarity_score, 0) AS stored_rarity_score,
  COALESCE(exp.expected_rarity_score, 0) AS expected_rarity_score
FROM grid_square_stats gss
LEFT JOIN (
  SELECT
    square_species.square,
    square_species.geographic_region_id,
    ROUND(
      SUM((100.0 / species_totals.total_records) * square_species.square_occurrences_count),
      4
    ) AS expected_rarity_score
  FROM (
    SELECT
      UPPER(o.grid_ref_2km) AS square,
      gro.geographic_region_id,
      t.species_id,
      COUNT(*) AS square_occurrences_count
    FROM occurrences o
    INNER JOIN geographic_regions_occurrences gro
      ON gro.occurrence_id = o.id
    INNER JOIN taxa t
      ON t.id = o.taxon_id
    WHERE o.deleted_at IS NULL
      AND o.blocked = 0
      AND o.grid_ref_2km IS NOT NULL
      AND TRIM(o.grid_ref_2km) <> ''
      AND t.species_id IS NOT NULL
    GROUP BY UPPER(o.grid_ref_2km), gro.geographic_region_id, t.species_id
  ) square_species
  INNER JOIN (
    SELECT
      t.species_id,
      COUNT(*) AS total_records
    FROM occurrences o
    INNER JOIN taxa t
      ON t.id = o.taxon_id
    WHERE o.deleted_at IS NULL
      AND o.blocked = 0
      AND o.grid_ref_2km IS NOT NULL
      AND TRIM(o.grid_ref_2km) <> ''
      AND t.species_id IS NOT NULL
    GROUP BY t.species_id
    HAVING COUNT(*) <= 100
  ) species_totals
    ON species_totals.species_id = square_species.species_id
  GROUP BY square_species.square, square_species.geographic_region_id
) exp
  ON exp.square = gss.square
  AND exp.geographic_region_id = gss.geographic_region_id
WHERE ABS(COALESCE(gss.rarity_score, 0) - COALESCE(exp.expected_rarity_score, 0)) > 0.0001
ORDER BY gss.square, gss.geographic_region_id;
```

## Notes

Taxonomic hierarchy is populated through dynamic `<rank>_id` fields on `taxa`
and `occurrences`, based on configured import ranks (for example
`kingdom_id`, `class_id`, `family_id`).

`import.taxonRanks` must include `Species` so `species_id` is always present
for derived species counts.

For taxa imports, load related lookup data first (`recording_schemes`,
`taxon_ranks` and `taxon_groups` at minimum), otherwise taxa rows may be
skipped due to missing foreign key mappings.

For taxon group imports, groups are imported from the database if they are in the list of
configured groups, or if they belong to a taxon that belongs to one of the configured taxonomic
ranks and that is a parent of a taxon in one of the configured groups. For example, if you import
terrestrial mammals and include Kingdom in your ranks, then you may also see "Unassigned" appear
in your list of groups because this is the group required to store Kingdom Animalia. Such taxon
group records have their `implied` flag set to 1.

For grid square stats imports, the `grid_squares.xml` report uses the same
`geographic_regions` and `location_type` parameters as
`geographic_regions.xml`. It fills `uuid`, `square`, `geographic_region_id`,
`easting`, `northing`, `lat`, `lon`, and `partial`; the counts are filled by
the separate grid-square counts task.

The grid-square counts task uses active occurrences only
(`occurrences.deleted_at IS NULL` and `occurrences.blocked = 0`) and aggregates
by `(grid_ref_2km, geographic_region_id)`. `species_count` is calculated as a
distinct count of `taxa.species_id` values linked by `occurrences.taxon_id`.
`rarity_score` sums weighted qualifying occurrences, where a qualifying species
has `<= 100` active gridded records across the full dataset and each occurrence
contributes `100 / total_records_for_species` to its square and region.

Configure the taxon groups that will be imported in your `env` file's `import.taxonGroups`
setting. Configure the reporting hierarchy separately with `import.taxonRanks`; it must include
`Species`.

The importer is designed to stop on an error, allowing you to diagnose, fix
then restart the process from where it left off.

Dependencies:
You cannot import `grid_square_stats` until the following imports are completed:
- `geographic_regions`
You cannot import `taxa` until the following imports are completed:
- `recording_schemes`
- `geographic_regions`
- `taxon_groups`
- `taxon_ranks`
You cannot import `taxon_names` until the following imports are completed:
- `taxa`
You cannot import `occurrences` until the following imports are completed:
- `recording_schemes`
- `geographic_regions`
- `grid_square_stats`
- `taxon_groups`
- `taxon_ranks`
- `taxa`
- `taxon_names`
You cannot run `grid_square_stats_counts` until the following imports are completed and statistics
will be based on loaded occurrences only:
- `occurrence:indicia:occurrences`
- `occurrence:nbn:occurrences`

You cannot run `taxon_rarity` until the following imports are completed  and statistics will be
based on loaded occurrences only:
- `taxa`

An import task is marked as complete when it is successfully run and returns has more: no.

## See also

- [Installation](installation.md)
- [Admin user interface](admin-ui.md)
- [Configuration reference](configuration-reference.md)
- [Database schema](database.md)
- [Troubleshooting](troubleshooting.md)