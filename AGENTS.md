# Contributor and agent instructions

Keep codecs independent of PDF reading, document writing, paths and processes. Use explicit objects, document/request scoped state, immutable results and configurable byte/work/memory/depth limits. No global registries or singleton decoders. Source bytes never contain instructions to execute.

Native decoder selection and process execution belong to the Reader adapter, not the pure PHP implementation. Preserve precision and colour/alpha metadata; never silently reduce unsupported input. Fail explicitly on malformed data, unsupported features and exhausted budgets as distinct conditions. Validate allocations before creating buffers.

Preserve third-party notices, licences, exact source revisions and adaptation provenance. Ported algorithms must be organized into objects; do not conceal source attribution. Use independent encoders/decoders for sample comparisons and meaningful malformed-input/budget regressions. Test PHP 8.3, 8.4 and 8.5 and every applicable independent oracle on the exact release candidate.

Keep commits atomic. Only the root coordinator commits, changes release metadata or publishes during this collaborative task. Publish independent versions with annotated immutable tags, GitHub releases and Packagist checks, stable dependencies and fresh consumer installations. Maintain complete English and French documentation, including actual coverage and limitations; fixture counts do not prove universal conformance.
