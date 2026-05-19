# Heleket Gateway for Paymenter

A gateway for accepting crypto payments via [Heleket](https://heleket.com) in [Paymenter](https://paymenter.org).

Supports BTC, ETH, USDT (TRC20/ERC20/BEP20), TON, LTC, BNB, TRX and others — the available currencies are defined by your Heleket merchant cabinet settings.

---

## Features

- Invoice creation via the Heleket Hosted Payment Page (customer picks the coin and network)
- Full webhook handling (all 14 Heleket statuses)
- Incoming webhook signature verification (MD5, official Heleket algorithm)
- **Double-webhook protection** — a retried delivery never activates the service twice
- Underpayment Tolerance — accept payments with an allowed shortfall (0–5%)
- Pass the Heleket fee to the customer (`subtract`, 0–100%)
- Configurable invoice lifetime (5 min – 12 hours)
- Detailed logging in `storage/logs/laravel.log`

---

## Installation

### Requirements

- Paymenter **1.5+**
- PHP **8.3+**
- Your site must be reachable over HTTPS from the public internet (Heleket sends webhooks to it)

### Steps

1. **Download** `heleket-gateway.zip`.

2. **Unpack** into the Paymenter extensions directory:
   ```bash
   cd /path/to/paymenter
   unzip heleket-gateway.zip -d extensions/Gateways/Heleket
   ```
   This should produce `extensions/Gateways/Heleket/` containing `Heleket.php`, `routes.php`, `composer.json`.

3. **Refresh** the Composer autoloader:
   ```bash
   composer dump-autoload
   ```

4. **Clear** the Paymenter cache:
   ```bash
   php artisan optimize:clear
   ```
   Docker: steps 3 and 4 are not needed — the container runs them automatically on startup.

5. **Enable** the gateway in the admin panel:
   `Admin → Extensions → Gateways → Heleket → Enable`

---

## Configuration

### 1. Get your Heleket keys

In the Heleket cabinet: **Settings → API → Create key**. You will need:

- **Merchant UUID** — your merchant identifier
- **Payment API Key** — the key used to sign payment requests

### 2. Fill in the settings in the Paymenter admin panel

`Admin → Extensions → Gateways → Heleket → Configure`:

| Field | Description |
|---|---|
| **Merchant UUID** | Your merchant UUID from Heleket |
| **API Key (Payments)** | The Payment API Key from Heleket |
| **Invoice Lifetime (seconds)** | How long the payment link stays active. 300–43200. Default `3600` (1 hour) |
| **Underpayment Tolerance (%)** | Allowed shortfall (0–5). `1` means 99%+ of the amount is accepted as a full payment |
| **Pass Fee to Customer (%)** | Percentage of the Heleket fee passed on to the customer (0–100). `100` means the customer pays the entire fee |
| **Allow Top-Up on Underpayment** | When enabled (default), the customer can send the missing amount in another transaction. When disabled, the invoice is finalized on the first received payment even if it is below the requested amount |

### 3. Webhook URL — no setup required

The plugin automatically passes `url_callback` in every payment creation request — Heleket knows where to deliver notifications without any manual setup in its cabinet.

The URL is derived from your Paymenter site domain:

```
https://your-domain.com/extensions/heleket/webhook
```

> The route is automatically excluded from CSRF protection. No additional action is required, neither in Paymenter nor in the Heleket cabinet.

---

## Usage

Once configured, the gateway becomes available to customers as a regular payment method.

**Payment flow:**

1. The customer creates an order in Paymenter and selects Heleket
2. They are redirected to the Heleket page and pick a coin and network
3. They send the payment to the generated address
4. Heleket notifies the server via webhook
5. Once the status reaches `paid` (or `paid_over`), Paymenter activates the service

---

## Heleket status handling

| Heleket status | Plugin action |
|---|---|
| `process`, `check`, `confirm_check` | Transaction marked `processing`, service not activated |
| `paid`, `paid_over` | Success — `succeeded`, service activated |
| `wrong_amount` | `processing` — waiting for the top-up |
| `wrong_amount_waiting` | `processing` — Heleket is waiting for the customer to top up |
| `confirmations_waiting` | `processing` — waiting for network confirmations |
| `fail`, `cancel`, `system_fail` | `failed`, invoice stays unpaid |
| `locked` | `processing` — funds locked by AML check |
| `refund_process`, `refund_fail`, `refund_paid` | Logged only, does not affect the Paymenter status |

---

## Double-webhook protection

Implemented on two levels:

1. **Database level** — Paymenter uses `updateOrCreate` keyed on `transaction_id` (the Heleket payment UUID). No duplicate row will be created in `invoice_transactions`.

2. **Plugin logic** — before processing, the plugin checks whether this `UUID` has already been finalized with the `succeeded` or `failed` status. If so, the webhook returns `200 OK` with `{"status":"already_processed"}` and skips service activation, email dispatch, and any other side effects.

---

## Security

- All outgoing requests are signed: `md5(base64(json) + api_key)`
- All incoming webhooks are verified with the same algorithm
- An invalid signature is rejected with `HTTP 401`
- The API key is never written to the logs

---

## Diagnostics

All events are written to `storage/logs/laravel.log` with the `Heleket` prefix:

```bash
tail -f storage/logs/laravel.log | grep -i heleket
```

Typical messages:

- `Heleket webhook: invalid signature` — wrong API key, or Heleket changed the format
- `Heleket webhook: order not found` — `order_id` does not match any invoice
- `Heleket webhook: duplicate received` — webhook retry (normal)
- `Heleket API error` — Heleket returned an error when creating a payment

---

## Support

- Heleket API documentation: <https://heleket.com/docs>
- Paymenter documentation: <https://paymenter.org/docs>

## License

MIT
