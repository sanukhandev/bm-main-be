# Customer and agreement permission matrix

| Capability | Permission | Scope |
| --- | --- | --- |
| View customer records and PII | `customers.manage` | Active branch |
| Create, update, delete customers | `customers.manage` | Active branch |
| View agreements | Branch membership | Active branch |
| Create, edit, and lifecycle agreements | `agreements.manage` | Active branch |
| Post or change agreement payments | `accounts.post` | Active branch |
| View financial fields | `accounts.view` | Active branch |
| Raise or comment on disputes | `agreements.disputes` | Active branch |
| Override owner coverage | `agreements.override_coverage` | Active branch, with reason |

Agreement responses may remain visible to agreement users while customer identity fields are redacted unless `customers.manage` is present.
