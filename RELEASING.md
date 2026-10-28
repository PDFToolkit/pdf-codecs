# Releasing PDFToolkit image codecs

English | [Français](RELEASING.fr.md)

This optional package has independent versions, starting at `0.1.0`. Before
1.0, use a new minor version for features or incompatible API changes and a
patch version for compatible corrections. Composer obtains the version from
an immutable annotated `vX.Y.Z` tag; do not add a `version` field to its manifest.

## Prepare a candidate

1. Inspect local changes and existing remote releases. Commit implementation,
   regression coverage, independent validation and release documentation in
   coherent atomic changes.
2. Update both changelogs, README files, codec guides, provenance and licences.
   Describe the actual supported mechanisms, exclusions and oracle limitations.
   Keep the library independent of the PDF core, Reader and native processes.
3. Use stable dependencies and commit the development lock file. Run
   `composer validate --strict`, `composer install`, `composer check-platform-reqs`,
   `composer audit --locked` and `composer check`.
4. Run every applicable independent codec oracle. Compare exact coefficients
   or samples where the format permits it; state and justify rounding or
   interpolation tolerances. Preserve the reports and source identities.
5. Push the clean candidate and require all Quality jobs on PHP 8.3, 8.4 and
   8.5 to pass for its exact commit. Do not tag an untested follow-up commit.
6. Prepare bilingual release notes with the chosen version, compatibility,
   validated scope, material limitations and relevant guide links.

## Publish and verify

Create an annotated tag at the validated full commit SHA and push it without
force. Publish a GitHub release using the prepared notes. Never move or replace
a published tag; correct a published release with a new version.

Register the GitHub repository on Packagist for the first release. For every
release, verify that Packagist's stable version and source/dist references
identify the selected tag commit. Install the exact stable version in a fresh
consumer through the default Composer repositories, with no path or VCS
repositories. Check that the library installs without the core or Reader.
Verify the tag-triggered checks as well as the original candidate checks.

Reader's integration and the documentation site are separate releases. Update
Reader's optional package suggestion and its stable development dependency
after this package is published. Update the site's source inventory to the
exact published version and tag SHA, build guides/API from that independent
checkout, then validate and publish the site. Report release links, stable
installation results and validation evidence when the work is complete.
