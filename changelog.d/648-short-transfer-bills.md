### Changed

- **A bill's transfer can be received short** (#648): on a dine-in bill or a Bayar Belakangan bill, a *Jumlah diterima* below the transfer amount is recorded as a part payment instead of refused. The bill asks only the rest (**Bayar selisih**), keeps the money received, and is not split or paid together. `TransactionTenderService`, `TransactionSettlementService`.
