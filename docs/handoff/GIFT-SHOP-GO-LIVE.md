# Love Exchange Christmas gift shop: going live

The shop is a catalogue on a partner APPEAL (`Services\GiftShop`, `gates_org_campaigns.gift_shop_json`).
The donor fills a basket, the server prices it, and Paystack charges it to the organisation's own
subaccount. It does **not** need the Love Exchange operations switch: money goes through the
existing appeal checkout, with a receipt, as plan §0 already allows.

## Steps, in the console (no shell needed)

1. **Deploy and apply migrations.** `2027_06_23_gift_shop.php` adds two nullable columns.
2. **The organisation.** `/admin/partner-orgs`: the body that will buy and deliver (Love Exchange or
   Afrovanguard) must be **approved**, with CAC, SCUML and a **settlement account attached** (the
   Paystack subaccount is the bank account the money lands in). Without it, nothing can be published.
3. **The appeal.** The organisation creates it from its own dashboard (`/org`): title, target,
   closing date (for example 31 Dec 2026), and what happens to a shortfall, then **submit it for
   review**. Slug `christmas` reads best.
4. **The shop.** On the organisation's page in the console, on the appeal's row:
   **Add gift shop**. This installs the coordinators' Alimosho/Ilorin South price list.
5. **Publish** the appeal (same row).
6. **Feature at /love-exchange/christmas** (same row). That short link, and a "Give a Christmas gift"
   button on `/love-exchange`, now open the shop. Remove or close it and both disappear by themselves.

## What to promote

- Short link: `https://<site>/love-exchange/christmas` (302, so next season it can point elsewhere).
- Full link: `https://<site>/giving/<org-slug>/christmas`.

## What the donor sees and pays

- Packages and single items at **market price**, then **buying, packing and delivery (10%)** as its
  own line. Cash gifts carry no delivery charge.
- Optional fee cover and optional tip to Africa GATES, the same as every appeal.
- A receipt itemising the basket, the community chosen, and any fee or tip added.

## Before Christmas

- Coordinators confirm the prices; until then the page says prices are estimates.
- Editing prices in the console and the AI price check are the next release.
