# Security Policy

Thelia is free and open source software stewarded by [OpenStudio](https://www.openstudio.fr).
This policy explains how to report a vulnerability, what happens after a report, and
which versions receive security fixes.

## Reporting a vulnerability

**Never report a security problem through a public issue, discussion or pull request.**

Report it privately, in one of two ways:

- Preferred: open a private report from this repository's
  [Security tab](https://github.com/thelia/thelia/security/advisories/new)
  ("Report a vulnerability").
- Or email [contact@thelia.net](mailto:contact@thelia.net) with `[SECURITY]` in the
  subject line.

A useful report includes:

- the affected component and version (or branch and commit),
- a description of the vulnerability and its impact,
- steps to reproduce, or a proof of concept,
- a suggested fix or mitigation, if you have one.

We practice coordinated disclosure: please keep the details confidential until a fixed
release is available. We credit reporters in the advisory unless they prefer to stay
anonymous.

## Scope

In scope:

- the Thelia core: this repository and the packages published from it
  (`thelia/thelia`, `thelia/core`, `thelia/setup`, `thelia/config`),
- the official modules published under [thelia-modules](https://github.com/thelia-modules),
- the official themes published under [thelia-templates](https://github.com/thelia-templates).

Out of scope:

- third-party modules and themes — report them to their maintainers,
- vulnerabilities in upstream dependencies — report them upstream; we ship a fixed
  release once a patched version is available,
- issues specific to a website running Thelia — report them to the site owner.

## What to expect

| Step | Target |
|------|--------|
| Acknowledgement of your report | 72 hours |
| Triage and first assessment | 7 days |
| Fix for a confirmed vulnerability | 90 days |
| Public disclosure | Coordinated with you, once a fixed release is available |

These targets can shift for particularly complex issues; if they do, we keep you
informed.

## Advisories and CVEs

Confirmed vulnerabilities are published as
[GitHub Security Advisories](https://github.com/thelia/thelia/security/advisories) on
the affected repository once a fixed release is available. We request CVE identifiers
through GitHub for vulnerabilities affecting released versions.

## Supported versions

| Series | Branch | Supported | End of support |
|--------|--------|-----------|----------------|
| 3.5 | `3.5` | Yes — security fixes | — |
| 3.4 | `3.4` | Critical security fixes only — update to 3.5 | With the 3.6.0 release |
| 3.3 | `3.3` | No — update to 3.5 | With the 3.5.0 release |
| 3.2 | `3.2` | No — update to 3.5 | 19 November 2026, with the 3.4.0 release |
| 3.1 | `3.1` | No — update to 3.5 | 29 October 2026, with the 3.3.0 release |
| 3.0 | — | No — update to 3.5 | 16 September 2026, with the 3.1.0 release |
| 2.6 | `2.6` | No — update to 3.5 | 6 October 2026, with the 3.2.1 release |
| 2.5 and older | — | No | Ended |

Only the two latest minor series are supported. The latest one gets every security fix, the
one before it gets critical security fixes only, and a series reaches its end of support when
the second minor release after it ships. Bug fixes that are not security fixes ship in the
latest series only.

Thelia 3 is developed on a single trunk: a security fix ships in the next 3.x release, and
every 3.x release updates a 3.0.0 shop in place (see `UPDATE.md`). A maintenance branch is
only opened the day a fix has to ship without the changes waiting on `main`. Security fixes
are therefore released for the latest 3.x versions only: keep your installation on
the most recent release of its series.

## Published advisories

Advisories fixed in a release are listed in the release notes and on the
[Security tab](https://github.com/thelia/thelia/security/advisories). The 3.1.0 release
fixes GHSA-59cp-795h-6wgx, GHSA-m887-7g6m-w83g, GHSA-r63g-6wfg-v5v9 and, through
TwigEngine 1.0.9, GHSA-8ffm-2g9j-m8pp. The 3.1.1 release fixes GHSA-gvcv-hvpp-89gx and,
through the back-office theme 1.1.1, GHSA-j2c3-9c4q-c2ch. The 3.2.0 release fixes
GHSA-cfvv-2jvw-x2hp together with the back-office theme 1.2.0. The 3.2.1 and 3.1.2
releases fix GHSA-5524-qfxp-33v9, GHSA-7wrm-pcw6-4g9m and GHSA-gcgv-f8rf-w2wc; the
back-office themes 1.2.2 and 1.1.2 also fix GHSA-gcgv-f8rf-w2wc in the newsletter export.
The 3.2.3 and 3.1.4 releases fix GHSA-q679-2j8v-rh79, the 3.2.4 and 3.1.5 releases fix
GHSA-pq5m-7g9w-ppg8, and the 3.2.5 and 3.1.6 releases fix GHSA-g996-jgxj-cgh4. The 3.3.0
release carries all three. The 3.3.1 release fixes GHSA-g445-rq89-gwjx, which the 3.4.0
release carries too. The 3.4.1 release fixes GHSA-2gqc-8grg-8ff4, which the 3.5.0
release carries too. The 3.4.3 release and the back-office theme 1.4.1 fix
GHSA-vjxm-v4jr-64wj, which the 3.5.0 release carries too. The 3.4.5 release and the
back-office theme 1.4.2 fix GHSA-h4hm-25x4-rwp9, which the 3.5.0 release carries too. The 3.4.6 release and the
back-office theme 1.4.3 fix GHSA-hh5c-qxjf-7p67, which the 3.5.0 release carries too.
The 3.4.7 release, with the back-office theme 1.4.4, Flexy 1.5.1 and TwigEngine 1.1.7, fixes
GHSA-7r88-36pw-6v2h, GHSA-pvhf-cvc6-jg5w, GHSA-qcj5-w7gc-3mp6, GHSA-j392-p27r-pgmh,
GHSA-3wvr-94gv-r3mw and GHSA-q7fc-4pw7-hxvw, which the 3.5.0 release carries too.
The 3.4.8 release, with the back-office theme 1.4.5 and TwigEngine 1.1.9, fixes GHSA-89rj-4h5r-vqr2 and
GHSA-ff7f-p3wq-cp77, which the 3.5.0 release carries too.
The 3.4.9 release fixes GHSA-p292-4fxh-g8xq, which the 3.5.0 release carries too.
On the 3.3 line, the 3.3.4 release fixes GHSA-2gqc-8grg-8ff4 and, together with the
back-office theme 1.3.5, GHSA-vjxm-v4jr-64wj; the 3.3.5 release and the back-office theme
1.3.6 fix GHSA-h4hm-25x4-rwp9 and GHSA-hh5c-qxjf-7p67. The 3.3.6 release, with the
back-office theme 1.3.7, Flexy 1.3.4 and TwigEngine 1.1.7, fixes the same six advisories as 3.4.7.
The 3.3.7 release, with the back-office theme 1.3.8 and TwigEngine 1.1.9, fixes GHSA-89rj-4h5r-vqr2.
The 3.3.8 release fixes GHSA-p292-4fxh-g8xq.
GHSA-87cq-h957-hg2m is fixed in the modules themselves: TheliaBlocks 3.3.6, TheliaLibrary 2.8.2,
Page 2.2.7, HookAdminHome 3.0.7 and HeaderHighlights 2.3.5.
