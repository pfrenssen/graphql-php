# graphql-php

## About this fork: security backports for 14.x

This fork carries unofficial backports of the 15.x security fixes to 14.11.10, the last release of
the 14.x line. Upstream fixes security issues only in 15.x and does not accept changes to 14.x.
The backports are for projects that cannot move to 15.x yet, for example Drupal sites on
drupal/graphql 4.x, which requires `webonyx/graphql-php` ^14.

They are not supported by the webonyx/graphql-php maintainers: do not report problems with them
upstream. Upgrade to 15.x where you can.

Each advisory is one commit on its own branch, stacked on `14.x` in the order below. Branch
[`14.x-GHSA-xvw9-jpc5-m6cj`](https://github.com/pfrenssen/graphql-php/tree/14.x-GHSA-xvw9-jpc5-m6cj)
contains all of them. Each pull request names the upstream commit it ports and the proof of concept
results before and after the fix.

| Pull request | Advisory |
|---|---|
| [#1](https://github.com/pfrenssen/graphql-php/pull/1) | [GHSA-r7cg-qjjm-xhqq](https://github.com/webonyx/graphql-php/security/advisories/GHSA-r7cg-qjjm-xhqq), [GHSA-fc86-6rv6-2jpm](https://github.com/webonyx/graphql-php/security/advisories/GHSA-fc86-6rv6-2jpm), [GHSA-68jq-c3rv-pcrr](https://github.com/webonyx/graphql-php/security/advisories/GHSA-68jq-c3rv-pcrr) |
| [#2](https://github.com/pfrenssen/graphql-php/pull/2) | [GHSA-xm5x-qq66-pr94](https://github.com/webonyx/graphql-php/security/advisories/GHSA-xm5x-qq66-pr94) |
| [#3](https://github.com/pfrenssen/graphql-php/pull/3) | [GHSA-x958-wpc5-3pwf](https://github.com/webonyx/graphql-php/security/advisories/GHSA-x958-wpc5-3pwf) |
| [#4](https://github.com/pfrenssen/graphql-php/pull/4) | [GHSA-3q8h-w9h9-m9mh](https://github.com/webonyx/graphql-php/security/advisories/GHSA-3q8h-w9h9-m9mh) |
| [#5](https://github.com/pfrenssen/graphql-php/pull/5) | [GHSA-x56v-c3qc-pvvr](https://github.com/webonyx/graphql-php/security/advisories/GHSA-x56v-c3qc-pvvr) |
| [#6](https://github.com/pfrenssen/graphql-php/pull/6) | [GHSA-f74w-4g25-pc7p](https://github.com/webonyx/graphql-php/security/advisories/GHSA-f74w-4g25-pc7p) |
| [#7](https://github.com/pfrenssen/graphql-php/pull/7) | [GHSA-8vf2-xc29-jgjh](https://github.com/webonyx/graphql-php/security/advisories/GHSA-8vf2-xc29-jgjh) |
| [#8](https://github.com/pfrenssen/graphql-php/pull/8) | [GHSA-5g6h-mm4j-65qm](https://github.com/webonyx/graphql-php/security/advisories/GHSA-5g6h-mm4j-65qm) |
| [#9](https://github.com/pfrenssen/graphql-php/pull/9) | [GHSA-p6cx-pg5p-h3wc](https://github.com/webonyx/graphql-php/security/advisories/GHSA-p6cx-pg5p-h3wc) |
| [#10](https://github.com/pfrenssen/graphql-php/pull/10) | [GHSA-64g5-xmf8-4gxm](https://github.com/webonyx/graphql-php/security/advisories/GHSA-64g5-xmf8-4gxm) |
| [#11](https://github.com/pfrenssen/graphql-php/pull/11) | [GHSA-cm98-c8j7-cfgv](https://github.com/webonyx/graphql-php/security/advisories/GHSA-cm98-c8j7-cfgv) |
| [#12](https://github.com/pfrenssen/graphql-php/pull/12) | [GHSA-mv4h-fwrm-xmjg](https://github.com/webonyx/graphql-php/security/advisories/GHSA-mv4h-fwrm-xmjg) |
| [#13](https://github.com/pfrenssen/graphql-php/pull/13) | [GHSA-vfv6-vf9f-x8h6](https://github.com/webonyx/graphql-php/security/advisories/GHSA-vfv6-vf9f-x8h6) |
| [#14](https://github.com/pfrenssen/graphql-php/pull/14) | [GHSA-xvw9-jpc5-m6cj](https://github.com/webonyx/graphql-php/security/advisories/GHSA-xvw9-jpc5-m6cj) |

Not backported:

- [GHSA-h682-28vx-h9ff](https://github.com/webonyx/graphql-php/security/advisories/GHSA-h682-28vx-h9ff):
  14.11.10 is not affected, its `SingleFieldSubscription` rule does not rescan the document.
- [GHSA-g978-23cc-2hqm](https://github.com/webonyx/graphql-php/security/advisories/GHSA-g978-23cc-2hqm),
  [GHSA-49ch-qr58-h58v](https://github.com/webonyx/graphql-php/security/advisories/GHSA-49ch-qr58-h58v),
  [GHSA-7xh5-44rv-4vr4](https://github.com/webonyx/graphql-php/security/advisories/GHSA-7xh5-44rv-4vr4):
  they affect only the optional `QueryComplexity` and `QueryDepth` rules.

To use the backports with Composer, apply
[`backports/webonyx-graphql-php-14.11.10-security.patch`](backports/webonyx-graphql-php-14.11.10-security.patch)
to `webonyx/graphql-php` 14.11.10 with
[cweagans/composer-patches](https://github.com/cweagans/composer-patches). It is the combined diff
of the branches above, limited to `src/`, because the package archive does not contain `tests/`.
Copy it into your project rather than referencing it by URL. `composer audit` still reports the
advisories for 14.11.10, because it checks only the version.

The rest of this README is upstream's.

---

![CI](https://github.com/webonyx/graphql-php/workflows/CI/badge.svg)
[![Coverage Status](https://coveralls.io/repos/github/webonyx/graphql-php/badge.svg?branch=14.x)](https://coveralls.io/github/webonyx/graphql-php?branch=14.x)
[![Latest Stable Version](https://poser.pugx.org/webonyx/graphql-php/version)](https://packagist.org/packages/webonyx/graphql-php)
[![License](https://poser.pugx.org/webonyx/graphql-php/license)](https://packagist.org/packages/webonyx/graphql-php)

This is a PHP implementation of the GraphQL [specification](https://github.com/facebook/graphql)
based on the [reference implementation in JavaScript](https://github.com/graphql/graphql-js).

## Installation
Via composer:
```
composer require webonyx/graphql-php
```

## Documentation
Full documentation is available on the [Documentation site](https://webonyx.github.io/graphql-php/) as well 
as in the [docs](docs/) folder of the distribution.

If you don't know what GraphQL is, visit the [official website](http://graphql.org) first.

## Examples
There are several ready examples in the [examples](examples) folder of the distribution,
with a specific README file per example.

## Contributors

This project exists thanks to [all the people](https://github.com/webonyx/graphql-php/graphs/contributors) who contribute. [[Contribute](CONTRIBUTING.md)].

## Backers

<a href="https://opencollective.com/webonyx-graphql-php#backers" target="_blank"><img src="https://opencollective.com/webonyx-graphql-php/backers.svg?width=890"></a>

## Sponsors

Support this project by becoming a sponsor. Your logo will show up here with a link to your website. [[Become a sponsor](https://opencollective.com/webonyx-graphql-php#sponsor)]

<a href="https://opencollective.com/webonyx-graphql-php/sponsor/0/website" target="_blank"><img src="https://opencollective.com/webonyx-graphql-php/sponsor/0/avatar.svg"></a>
<a href="https://opencollective.com/webonyx-graphql-php/sponsor/1/website" target="_blank"><img src="https://opencollective.com/webonyx-graphql-php/sponsor/1/avatar.svg"></a>
<a href="https://opencollective.com/webonyx-graphql-php/sponsor/2/website" target="_blank"><img src="https://opencollective.com/webonyx-graphql-php/sponsor/2/avatar.svg"></a>
<a href="https://opencollective.com/webonyx-graphql-php/sponsor/3/website" target="_blank"><img src="https://opencollective.com/webonyx-graphql-php/sponsor/3/avatar.svg"></a>
<a href="https://opencollective.com/webonyx-graphql-php/sponsor/4/website" target="_blank"><img src="https://opencollective.com/webonyx-graphql-php/sponsor/4/avatar.svg"></a>
<a href="https://opencollective.com/webonyx-graphql-php/sponsor/5/website" target="_blank"><img src="https://opencollective.com/webonyx-graphql-php/sponsor/5/avatar.svg"></a>
<a href="https://opencollective.com/webonyx-graphql-php/sponsor/6/website" target="_blank"><img src="https://opencollective.com/webonyx-graphql-php/sponsor/6/avatar.svg"></a>
<a href="https://opencollective.com/webonyx-graphql-php/sponsor/7/website" target="_blank"><img src="https://opencollective.com/webonyx-graphql-php/sponsor/7/avatar.svg"></a>
<a href="https://opencollective.com/webonyx-graphql-php/sponsor/8/website" target="_blank"><img src="https://opencollective.com/webonyx-graphql-php/sponsor/8/avatar.svg"></a>
<a href="https://opencollective.com/webonyx-graphql-php/sponsor/9/website" target="_blank"><img src="https://opencollective.com/webonyx-graphql-php/sponsor/9/avatar.svg"></a>

## License

See [LICENSE](LICENSE).
