# FLAT Citation

Generates copyable citations for Islandora object pages using CMDI metadata from the Search API index selected in FLAT Browser settings (`flat_browser.settings:search_api_index`). If no index is selected, it falls back to `default_solr_index`.

## Requirements

- Drupal 10 or 11.
- BibCite, including its BibTeX and RIS submodules. BibCite provides the CSL processor, bundled styles, CSL locale data, and structured-format encoders.
- The selected Search API index must expose the FID field configured in `flat_browser.settings:fid_field` (normally `field_fid`) and the node IDs needed for indexed ancestry. The module uses Flat Browser's indexed repository to look up the current object by FID and its visible ancestors by node ID. It discovers the fields supplied by `flat_browser`'s Fedora XML processor in that index and uses their Solr values to recognize CMDI-bearing collections. `grouping_id` is excluded because the processor also populates it for nodes without CMDI. An indexed `has_cmdi_metadata` marker is used when present, but is not required. Collections and compound collections without indexed CMDI evidence do not show a citation block; other object nodes do, including files in compound objects. Citation details still depend on the available indexed citation properties.

## Output formats

Users can select and copy archival adaptations of APA 7th edition, MLA 9th edition, Chicago author-date (18th edition), AMA 11th edition, Vancouver, or IEEE citations. BibTeX, RIS, and CSL JSON are also available as structured exports. CSL styles are loaded from the CSL styles package installed with BibCite's citeproc dependency.

The repository's citation convention uses the **data collection or creation year
or range** in the citation-date position. Long-running collections do not require
a single publication date. Dates such as `2005–2008` remain meaningful citation
dates. Existing citation-date overrides retain priority. Missing dates stay
missing, and absent version numbers are not invented.

The selector uses the standard style names without an additional explanatory
note. The formats retain each style's name formatting, typography, access
date rules and punctuation where practical, while preserving the repository,
persistent locator, and collection/bundle context. The IEEE webpage branch is
adapted to retain the collection year/range; the IEEE and AMA webpage branches
use the repository supplied as publisher. This avoids dropping the repository
or duplicating it in other styles.

Structured exports use the same citation-date convention: CSL `issued`, BibTeX
`year`, and RIS `PY` are citation slots populated from collection/creation dates,
not assertions that those dates represent publication. CSL JSON preserves both
range bounds; RIS retains the full range in a note alongside its first-year `PY`.

APA is selected by default. The format selector changes the displayed citation,
and Copy citation copies readable styles as both formatted HTML and plain text
where the browser supports it. Rich-text editors can retain italics and other
citation formatting, while plain-text targets receive the text representation.
BibTeX, RIS, and CSL JSON always copy as plain text.

The citation record uses the configured Search API fields in order. The defaults prefer CMDI citation fields and fall back to indexed full/alternative title, EDTF creation date, and contributor fields. A missing date does not suppress an otherwise valid citation; citation styles can render an undated item. Existing related-citation details and CMDI comments remain displayed alongside the selectable citation.

## Contributor names

Contributor names remain literal until an interpretation has been reviewed.
The name-review tool proposes given/family parts using a configurable name order,
surname particles and known compound surnames. Proposals alone never change
citations. Approved names use structured parts in CSL JSON, allowing styles to
initialize and reorder names; all others retain their original spelling. Style
rules such as author-list truncation still apply.

Separate authors using multiple indexed values, semicolons, pipes, or newlines.
Commas, `and`, and `&` are preserved within names (including organizations).
Existing lists joined only by `and` or `&` must use an explicit separator to be
treated as multiple authors.

BibTeX encloses literal names in an extra brace pair. Approved names are exported
as `Family, Given` in BibTeX and RIS, with compound family names kept together.
RIS cannot prevent an importing application from interpreting literal names.
Use CSL JSON when explicit name structure or literal names must survive interchange.

Deploy the updated module and run `drush cr`. No configuration update or reindex
is required for existing indexed names.

## Extracting and reviewing names

The Drush commands export every distinct name in the selected indexed author
fields, propose an interpretation, and import explicitly reviewed decisions.
The default proposal order is **given names first, family name last**. Configure
the order, particles, registered compound surnames, and collection conventions
at `/admin/config/flat/citation` under **Name interpretation proposals**.
Existing installations use the same defaults without a configuration migration.

Examples of pending proposals:

| Original | Given | Family |
| --- | --- | --- |
| Ludwig van Beethoven | Ludwig | van Beethoven |
| María de la Cruz | María | de la Cruz |
| Jean Ngue Um | Jean | Ngue Um |
| John Michael Smith | John Michael | Smith |

The last example is an assumption: `Michael Smith` could also be a compound
surname. All proposals require review. Single names, comma-containing names,
likely organizations and suffix-containing names are flagged for manual review.
The original spelling remains available in every row. Particle and compound
matching ignores case but preserves the entered capitalization in proposals.

After deployment, run `drush cr` to discover the commands. From a bootstrapped
Drupal installation, export to a new local JSON file:

```sh
drush flat-citation:names-export /tmp/citation-names.json
```

The name-review commands are registered with the `drush.command` tag in
`flat_citation.services.yml`, alongside the module's other services. There is no
separate `drush.services.yml`; remove that obsolete file when updating an older
deployment by copying files over the existing module directory.

To review a collection separately, use its **Drupal node ID**, including the
collection itself and its descendants:

```sh
drush flat-citation:names-export /tmp/collection-42-names.json --collection=42
```

Optional `--order=given-first`, `--order=family-first` or `--order=unknown`
overrides the configured convention for that export. Without it, an export for
collection 42 uses its configured collection convention, then the global default.
An export without `--collection` uses the global default; it cannot infer each
name's convention across collections. Export collections separately when needed.

By default, the export uses **all** available configured citation-author fields,
including lower-priority sources, instead of stopping at the first populated
field. Use `--fields=cmd_actor_name,fedora_filtered_contributors` to select other
Search API field IDs. The example `cmd_actor_name` must first be mapped and
indexed on your site if you want all actors, including non-contributors. Names
absent from those indexed fields cannot appear in the report. Exact-value string
fields are required; fulltext fields can contain tokenized terms instead of names.
Unavailable default fields are reported; unknown explicitly selected fields fail.

The export follows the site's index namespace and current account visibility
filters, and includes published objects only. Use the appropriate Drush `--user`
when reviewing names visible to an administrator. Each name includes source
fields and counts. Counts sum source-value document frequencies for each field;
they are not counts of distinct people or exact document totals. Names are
deduplicated by their exact trimmed string, preserving case and spelling.
Semicolons, pipes and line breaks delimit lists; commas remain part of a name.
Facet pages are read until exhausted, and query failures or partial results abort
the export. Export files are never overwritten.

In the JSON `names` list, preserve `original` and edit `given`, `family`, and
`decision`. A reviewed row looks like:

```json
{
  "original": "Jean Ngue Um",
  "given": "Jean",
  "family": "Ngue Um",
  "decision": "approved",
  "reason": "Registered compound surname; assumed given-first order.",
  "source_counts": {"fedora_filtered_contributors": 12}
}
```

Keep the complete exported report, including `format`, `index`, and `collection`.
Use `approved` for a reviewed split, `literal` to explicitly keep the full name,
or leave `pending` for unresolved rows. The reason and counts are informational.
An approved split needs both given and family parts; single names can stay literal.
Validate the entire report without saving:

```sh
drush flat-citation:names-import /tmp/citation-names.json
```

Save the reviewed decisions explicitly:

```sh
drush flat-citation:names-import /tmp/citation-names.json --apply
```

Decisions match the exact original string. A collection-scoped review applies to
citations for that collection and its descendants. The nearest scoped decision
takes priority over more distant scopes and global decisions. A global review
applies everywhere; use scoped reviews when the same string needs different
interpretations. This is string matching, not person identification.
Collection-level aggregate citations use the collection's own scope, so descendant
overrides are not applied to an aggregate whose source identity is unknown.

Imports merge reviewed rows and preserve unrelated decisions. Pending rows leave
existing decisions untouched. To undo a split, re-export its scope and change the
row to `literal`. Saving the configuration invalidates citation caches; no reindex
or source metadata changes are needed. Exporting and importing without `--apply`
do not change citations.

## Caching

The citation block is cacheable; it no longer disables the page cache. The
generated markup is cached in `cache.data` per object, path, Solr visibility
identity, language and UTC day, because FLAT Browser builds the block directly
rather than through the render cache. It is tagged with the Search API list tag
of the index (invalidated after every indexing run), the index configuration,
the indexed object and its ancestors, `node_list`, `flat_browser_hierarchy` and
the citation, browser, site and permission settings. The block varies by path,
route, user (the visibility filter) and interface language. Its max-age ends at
the next UTC midnight (the "accessed" date) and is at most one hour; after an
empty result or a failed Solr query it is five minutes, and an exception is not
cached. Collection aggregation reads at most 500 distinct values per field:
authors are limited to the first 500, and a truncated date facet is ignored in
favour of the paired date-bound statistics.

Drupal's internal page cache ignores max-age, so where the block is placed on a
page-cacheable route the "accessed" date is renewed only when one of the tags
above is invalidated. FLAT Browser routes are `no_cache`, so this does not apply
there.

## Setup

1. Enable `flat_citation`; Drupal will enable the required BibCite modules.
2. FLAT Browser embeds the citation block in its right pane on Islandora object pages; no separate block placement is needed there. The block can also be placed in a theme region for standalone pages.
3. Visit `/admin/config/flat/citation` (Configuration → FLAT → FLAT Citation) to map citation elements to field IDs from the active FLAT Browser Search API index. Enter one field ID per line in priority order. The page lists field IDs currently present in that index. Existing installations use the original mappings until this form is saved.
4. The module recognizes object pages matching the configured `path_prefix` (default `/islandora/object/`). No new index field or reindex is needed if the chosen fields are already indexed.

## CMDI date-field fallback

When none of the configured citation-date fields has a value, the generator
uses the indexed CMDI date start/end pair. The default fields are
`cmd_date_start` and `cmd_date_end`; if Flat Browser's date facet selects another
pair, that pair is used. The facet need not be enabled for citation lookup.

A period within one calendar year produces that year (`2004`). A period spanning
several years produces a year range (`2004–2006`). The nearest object with a
complete, valid pair supplies the fallback, so files can inherit the recording
date from their parent bundle. The generator never combines bounds from different
objects or arbitrarily pairs multi-valued bounds. Missing or invalid dates leave
an otherwise valid citation undated.

For files and bundles, existing configured citation dates retain priority, including explicit
`citation_date` values in ancestors. For collections, explicit citation dates
take priority over descendant aggregation, as described below. An explicitly empty date mapping still
omits the date. The new fallback works with existing configuration without adding
field IDs to the citation settings. No source XML or node values are changed.

CSL JSON stores both range endpoints as structured `date-parts`, and the adapted
citation styles all retain the range, including IEEE. BibTeX retains the year range
in its `year` value. RIS retains the first year in `PY` and the complete range
in a `N1` note, rather than putting an interval into its single-year field.
Explicitly mapped year ranges, including hyphen/slash/en-dash ranges and ISO date
intervals, also retain both endpoints. Existing single-date precision is retained.

For year-only intervals, the renderer omits unavailable month/day parts from the
issued-date style rules. This prevents stray punctuation such as
`2005–2008, –` in APA or an extra dash after the title in Chicago. Dates with
month/day precision, access dates, title punctuation, and structured exports are
unaffected.

Deploy this module and run `drush cr`. No additional reindex is needed if the
CMDI date fields are already populated in Solr. The CMDI date setup and targeted
indexing described in Flat Browser's `README-cmdi-dates.md` supply those fields.

## Collection authors and date ranges

The original Drupal 7 implementation remains in the module repository's `main`
and `dev` branches (`includes/CitationGenerator.inc`). Collection citations
restore its descendant facet fallback:

- Explicit `citation_authors` and `citation_date` values on the collection or its
  ancestors take priority. Custom mapped fields populated on those objects also
  retain priority. Search API aliases are recognized by their property paths.
- When there is no author override, the generator facets the configured automatic
  contributor fields across all visible descendants. It uses the first populated
  field in mapping order and returns every distinct contributor, sorted by the
  indexed value. Facet counts never determine the ordering or limit the authors.
- When there is no date override, valid descendant creation dates supply the
  earliest and latest years. If those fields have no valid dates, the configured
  CMDI date pair supplies the minimum start and maximum end, requiring both bounds
  on each matching descendant. Unknown, unspecified and malformed dates are skipped.
- The selected Search API index and its configured ancestor field
  (`flat_browser.settings:search_api_ancestor_field`, normally `field_descendant_of`)
  scope both queries to the selected collection's full subtree. Publication,
  namespace and visibility filters are applied. Browser keywords, selected facets,
  pagination and view mode do not change the citation.
- If aggregation is empty or unavailable, the existing object/ancestor fallback
  remains available. Empty author or date mappings still omit that element. Files
  and bundles keep their existing ancestor behavior.

Only fields enabled in the citation mappings participate in the facet fallback;
descendant `citation_authors` and `citation_date` overrides are excluded because
they describe those items. No Drupal 7 Solr field names are required. Deploy this
module and run `drush cr`. Existing indexed contributor, date and ancestor fields
need no reindex. The package requires the current Flat Browser date parser.

### CMDI-bearing collection root

Citation ancestry uses indexed numeric NIDs and selects the highest visible
Collection/Compound Collection with `has_cmdi_metadata` set to true. DC-only
ancestors and gaps between CMDI-bearing collections do not become citation
roots. Grouping IDs and other extracted metadata are not evidence of a CMDI
file. Deploy the accompanying `flat_browser` update `10011` and complete the
pending reindex to populate the required fields before checking citations.
