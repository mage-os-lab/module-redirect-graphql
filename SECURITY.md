# Security policy

## Supported versions

| Version | Supported |
| --- | --- |
| 1.x | yes |
| < 1.0 | no |

## Reporting a vulnerability

Please don't open a public GitHub issue for a security problem. Use GitHub's private advisory flow
for this repository (Security, then "Report a vulnerability"), with a concise title and
reproduction steps. The maintainers are notified privately.

## What to expect

- Acknowledgement within five working days.
- Triage and severity assessment within ten working days.
- A fix plan or a published advisory within thirty days of the report, depending on severity.
- Coordinated disclosure; the reporter is credited in the release notes unless they prefer not.

## Scope

In scope: an open redirect or information disclosure through the `route` query that this module
answers; a response served from a cache that should not have been cached.

Out of scope: issues in Magento / Mage-OS core or in unrelated modules; denial of service by volume;
findings that need admin access already granted by the merchant. Redirect targets are checked by
`MageOS_Redirect` (the matcher); report target-validation problems there.
