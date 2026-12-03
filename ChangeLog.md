# Changelog

## 1.0.0

- "Pay with crypto" on Dolibarr's online payment page for invoices and orders, through Orboni's payment page.
- Payments recorded by themselves from Orboni's webhook, the customer's return and a scheduled read-back: the invoice classified paid with a "Crypto (Orboni)" payment on the chosen bank account; an order invoiced and billed.
- Events on the invoice or order for payments on their way, part paid, held for review, expired, reversed, paid again and paid twice; a reversed payment deleted and the invoice waiting again.
- An invoice or order cancelled, set back to draft or deleted closes its open Orboni pages, and is refused while a payment is on its way or being recorded.
- Dolibarr 17 or later.
