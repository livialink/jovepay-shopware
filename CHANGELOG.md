# 1.0.1

- Security: payment notifications are now verified with your IPN secret. Version 1.0.0 did not check signatures, so an order could be marked paid without payment. Update as soon as possible
- Security: the customer's return URL can no longer change the payment state
- Security: a notification must match the order number, currency and amount
- An order is marked paid only when the payment is finished, no longer when it is only confirmed
- Payment cannot start until both the API key and IPN secret are set. Check both before updating
- Testnet payments are refused when the shop is in live mode
- Checkout parameters are now signed with your IPN secret, so changes made in the customer's browser can be detected

# 1.0.0

- Initial release
