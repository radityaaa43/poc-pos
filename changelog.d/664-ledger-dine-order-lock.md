### Fixed

- **Paying a split part no longer deadlocks with serving its order**: the cash part, the gateway webhook and the transfer confirm lock the dine order before the bill, as serving and the kitchen do. `#664`.
