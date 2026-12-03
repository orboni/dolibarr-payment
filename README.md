# Orboni for Dolibarr

Crypto payments for Dolibarr invoices and orders, paid straight to your own wallets: USDT, USDC, BTC, ETH, SOL, TRX and more, 17 coins on 16 networks. Orboni never holds your money and never has your keys.

The module adds **Pay with crypto** to Dolibarr's online payment page, the page your customer opens from an invoice's or order's payment link (in the email Dolibarr sends, on the PDF, or copied from the card). The customer pays on Orboni's payment page, and Dolibarr records the payment by itself: the invoice is classified paid, with a payment of the type "Crypto (Orboni)" on your bank account, as with any other online payment.

## Requirements

- Dolibarr 17 or later (tested on 17.0.4 and 24.0.4), PHP 7.1 or later, MySQL/MariaDB or PostgreSQL.
- The Invoices and Agenda modules (Orders for orders, Banks to record payments on a bank account, Scheduled jobs for the read-backs).
- An [Orboni](https://orboni.com) account with the wallets you want to be paid to.

## Install

1. Download `module_orboni-<version>.zip` from the latest release on https://github.com/orboni/dolibarr-payment.
2. In Dolibarr, open **Home → Setup → Modules/Applications**, the tab **Deploy/install external app/module**, and upload the zip. (Or unzip it into `htdocs/custom/`, so the module is in `htdocs/custom/orboni`.)
3. Find **Orboni** in the modules list (under "Interfaces with external systems") and switch it on.

## Set it up

1. In the [Orboni dashboard](https://orboni.com), add your wallets and copy a secret key (Developers → API keys): a test key (`sk_test_…`) first.
2. In Dolibarr, open the module's settings (the gear beside **Orboni** in the modules list). Paste the key, choose the bank account crypto payments are recorded on, and save. Saving checks the key with Orboni.
3. If the settings page says Dolibarr has no online payment key, press **Make a key**. Before Dolibarr 24 it may also ask you to give each payment link its own key: press **Give each link its own key** (payment links sent before stop working; Dolibarr makes new ones).
4. In the Orboni dashboard, under Developers → Webhooks, add an endpoint at the **Webhook address** the settings page shows, with the `checkout.session.*` events. Paste its signing secret (`whsec_…`) into the settings and save.
5. Make sure Dolibarr's scheduled jobs run every few minutes: the settings of the Scheduled jobs module show the command line (or the URL) to run from your server's cron.
6. Validate a test invoice, open its online payment link, press **Pay with crypto** and then *Simulate payment* on Orboni's page. The invoice is classified paid. Then save your live key (`sk_live_…`).

## How payments move

| On Orboni | In Dolibarr |
|---|---|
| Paid in full | The invoice is classified paid, with a payment "Crypto (Orboni)" on the settings' bank account. An order is invoiced (its invoice validated and paid) and classified billed, as with Dolibarr's own online payments; an order invoiced already is paid on its invoices |
| On its way, part paid, held for your review | An event on the invoice or order; it keeps waiting |
| Page expired unpaid | An event; the customer can pay again from the same link |
| Page closed part paid | An event: settle it with the customer. Record what arrived as a payment by hand, and the payment link opens a page for the rest; until something is recorded, the link asks the customer to contact you |
| Money left the chain after it was paid | The payment this module recorded is deleted and the invoice waits for its money again, with an event. A down payment invoice Dolibarr has already turned into a discount for the customer is left as it is, with an event, for you to settle (Dolibarr does not reopen one either) |
| Paid in full again | A new payment; paid again |
| Paid, but Dolibarr cannot record it as it is (an order whose invoices were partly paid another way or are in more than one currency; an order not invoiced yet whose total changed since its page was made) | Nothing recorded, nor invoiced; one event and a line in the module's log for your accountant |

The events are in the invoice's or order's **Events/Agenda** tab, recorded as the user the settings name.

A payment within your underpayment tolerance (1% by default, set in the Orboni dashboard's payment page settings) counts as paid, and is recorded for the whole amount asked.

The payment link opens the same Orboni page while it has more than five minutes left; with less, it makes a new one and leaves the old one open, since a transfer may be on its way there. Once the invoice or order is paid, on any page or another way, its pages still open with nothing paid on them are closed at Orboni, so money sent to one later is held for your review instead of paying twice. Once a payment has arrived on a page, the link never opens another one: if the document still asks for it (its payment deleted by hand, say), the customer is told the money arrived and to contact you.

A scheduled job, every five minutes, reads pages back from Orboni, so payments are recorded even when a webhook does not arrive: ten minutes after a page opens, from two minutes to 25 hours after it runs out (Orboni still completes a payment that arrives up to a day late), every few hours for up to 14 days while a payment is on its way or held for your review, and for two days after it is paid.

An invoice or order is not cancelled, set back to draft or deleted while its payment is on its way or being recorded. Doing so closes its pages at Orboni that can still be paid, so money that still arrives on them is held for your review in the Orboni dashboard and never recorded by itself.

The full guide: https://orboni.com/docs/dolibarr

## Pricing

The module is free. Orboni charges 0.5% of each completed live payment: no monthly fee, no setup fee; test payments are never billed.

## Support

support@orboni.com

## License

GPL-3.0-or-later (`COPYING`).
