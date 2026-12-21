# Security policy

IntraPress decides who sees which internal content. Content that reaches people outside
its audience is therefore a security vulnerability, not an ordinary bug.

## Supported versions

IntraPress is in early development and has no release yet. Do not use it for real data.
Security fixes are made on the `main` branch. After the first release, the latest released
version is supported.

## Reporting a vulnerability

Please do not report vulnerabilities in public: not in issues, not in pull requests and
not on easyq.info. Report them through GitHub's
[private vulnerability reporting](https://github.com/RamonKaes/intrapress/security/advisories/new)
with:

- the steps to reproduce the problem
- the version or commit of IntraPress, and the versions of WordPress and PHP
- what an attacker could see or do

Please use made-up data, never real personal data.

You get an answer within a week. Once a fix is available, the report is published as a
security advisory, with credit to you unless you do not want it.

## Not covered

Anyone with access to the server, the database or the installation of plugins can bypass
the protection of IntraPress. This is a known limit, not a vulnerability.
