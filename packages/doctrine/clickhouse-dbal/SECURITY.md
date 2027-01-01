# Security policy

## Supported versions

Only the latest stable major line receives security fixes.

| Version | Supported |
| --- | --- |
| 1.x | Yes |
| < 1.0 | No |

## Reporting a vulnerability

Do not open a public issue for a suspected vulnerability.

Use GitHub's private vulnerability reporting or security-advisory flow for
`lucasacoutinho/clickhouse-dbal`. Include:

- the affected version or commit;
- the smallest reproducible query or configuration;
- whether untrusted input is required;
- the expected and observed behavior;
- any practical impact or proof of concept.

Avoid including production credentials, certificates, customer data, or
publicly reachable ClickHouse endpoints. A maintainer will acknowledge the
report privately and coordinate validation, remediation, and disclosure.

## Trust boundaries

Normal DBAL parameter bindings are sent through PDO placeholders. Raw SQL,
`executeQuery()` and `executeStatement()` strings, and ClickHouse schema
expressions passed by the application are trusted-input surfaces and must not
contain unvalidated user input.
