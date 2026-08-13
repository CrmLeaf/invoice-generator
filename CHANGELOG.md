# Changelog

Notable changes to `crmleaf/invoice-generator`.

Format per [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versioning
per [Semantic Versioning](https://semver.org/spec/v2.0.0.html) - with one extra
rule this package observes, because it computes statutory figures:

> **Any change that alters a published result is at minimum a minor release**,
> and is listed under `Changed` with the notification, circular or Act section
> that prompted it.

## [Unreleased]

## [1.0.0] - 2026-08-12

### Added

- Initial release. Produces a GST-compliant tax invoice: HSN or SAC per line, taxable value, the correct tax heads for the place of supply, and the invoice total in both figures and words.

### Statutory basis

- CGST Rules 2017, rules 46 and 47 - the particulars a tax invoice must carry - with the IGST versus CGST/SGST split decided by the place of supply under sections 10 and 12 of the IGST Act 2017.

[Unreleased]: https://github.com/crmleaf/invoice-generator/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/crmleaf/invoice-generator/releases/tag/v1.0.0
