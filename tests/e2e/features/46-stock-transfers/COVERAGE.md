# 46-stock-transfers

| Steps | Roles |
|---|---|
| `01-draft-send-receive`: draft, in transit, completed with per-warehouse stock and mutations; `02-cancel-and-guards`: cancel a draft or an in-transit transfer, form guards, role access; `03-send-more-than-in-stock`: sending more than the source holds is refused with the reason, nothing leaves the source (#123); `04-single-warehouse-receiver`: a user of only the receiving warehouse opens and receives an in-transit transfer, a user of neither gets 404 (#759) | manager, cashier, stock-opname, receiver and outsider (one outlet each) |
