# flat_citation
A Drupal 11-compatible module that generates a citation from CMDI metadata in Solr and displays it in a block.

Requires the following fields to be indexed in Solr, as non-tokenized fields:
* ancestors_ms
* PID
* dc.title
* dc.identifier
* cmd.Contributor
* cmd.CreationDate
* cmd.url
* RELS_EXT_hasModel_uri_ms
* RELS_EXT_isConstituentOf_uri_ms

The module assumes that nodes above the individual collection level do not have CMDI metadata.

## Drupal 11 setup
1. Enable the module.
2. Place the block `FLAT citation from CMDI metadata` in a theme region.
3. Configure module settings in `flat_citation.settings`:
   - `solr_url`: Solr base URL (for example `http://localhost:8080/solr/<core>`).
   - `namespace_restriction`: Optional namespace filter used in Solr queries.
   - `path_prefix`: Path prefix used to detect object pages (default `/islandora/object/`).
