# Changelog

English | [Français](CHANGELOG.fr.md)

## Unreleased

## 0.1.2 - 2026-12-12

- Accept JPEG Adobe APP14 segments that carry application bytes after their twelve defined bytes, as image editors write them for progressive files. The transform is still read from its defined position and keeps its precedence. These images were previously rejected as malformed; a segment too short to hold the transform remains malformed.
- Add an independently encoded RGB fixture with an extended APP14 segment to the exact IJG coefficient and Poppler sample comparisons, and unit regressions for extended, truncated and conflicting segments. Public APIs, limits and every other decoding rule are unchanged.
- Build the pinned OpenJPEG oracle from its static library alone. The unused codec executables linked the host's PNG, TIFF and LCMS2 development files, which made this test-only build depend on the host image. The oracle itself is unchanged.

## 0.1.1 - 2026-11-09

- Update the locked development dependency `symfony/filesystem` to 7.4.23, addressing [GHSA-6prc-h956-hxjq](https://github.com/symfony/symfony/security/advisories/GHSA-6prc-h956-hxjq) in the code-style toolchain.
- Preserve production code, public APIs, PHP requirements and every other locked package version and source reference.

## 0.1.0 - 2026-10-28

- Introduce the independent optional `pdftoolkit/pdf-codecs` package for 64-bit PHP 8.3+. Production dependencies contain neither PDFToolkit core/Reader nor native programs or image extensions.
- Add explicit decoder/request/limit objects and immutable component planes retaining precision, signed samples, sampling geometry, image origin, colour alternatives, ICC data, alpha/channel associations and chroma-key metadata.
- Decode PDF eight-bit sequential/progressive JPEG with exact quantized coefficients, restart handling, component sampling and explicit PDF colour-transform precedence.
- Decode PDF JPEG 2000 component streams and containers, including packet organizations, wavelet transforms, declared precision, palette/channel mapping and colour metadata. The bilingual JPEG 2000 matrix records supported Part 1/Part 2 mechanisms and exclusions.
- Decode PDF bilevel JBIG2 embedded/global streams, arithmetic/Huffman/MMR regions, symbol dictionaries, refinement, text, patterns, halftones, retained contexts and the extended adaptive template.
- Apply per-request input/output, allocation, work, geometry, metadata, segment and nesting budgets. Keep malformed data, unsupported mechanisms and resource exhaustion as separate typed errors; do not silently reduce samples or relax limits.
- Retain Apache-2.0 PDF.js and MIT Reader adaptation notices, exact source identities and fixture provenance. Provide independent JPEG/OpenJPEG/JBIG2/Poppler comparisons, explicitly labelled normative vectors, malformed-input regressions and PHP 8.3/8.4/8.5 qualification.
- Include a local-file example, English/French codec and architecture guides, security reporting and an independent release workflow. Native discovery and native-first/PHP-fallback selection belong to Reader's adapter.
