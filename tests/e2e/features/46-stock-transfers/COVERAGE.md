# 46-stock-transfers

| Steps | Roles |
|---|---|
| `01-draft-send-receive`: draft, in transit, completed with per-warehouse stock and mutations; `02-cancel-and-guards`: cancel a draft or an in-transit transfer, form guards, role access; `03-send-more-than-in-stock`: sending more than the source holds is refused with the reason, nothing leaves the source (#123) | manager, cashier, stock-opname |
