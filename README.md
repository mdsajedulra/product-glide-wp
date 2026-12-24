# Product Glide (WordPress plugin)

All-in-one WooCommerce order hub: Steadfast + Carrybee courier, fraud check, invoices, package builder,
WhatsApp, profit & stock, screenshot order creator, team performance.

## Releasing an update to every site

```bash
tools/release.sh 1.5.1 "Short note about what changed"
```

This bumps the version, commits and pushes to `main`. The **Release** GitHub Action sees the
new version, creates tag `v1.5.1`, builds `product-glide.zip` and attaches it to a GitHub Release. Each site then shows **Update available** on the Plugins page.

## Sites need no token

The repository is public, so every site with Product Glide installed checks the latest
Release on its own (cached for 6 hours; Settings → Updates → *Check now* forces a check).

## Combo products

Any simple product can be a combo: in the product editor open the **Combo** tab, pick the products
that go into one combo and how many of each. The combo keeps no stock of its own: a sale takes the
components out of stock, a cancelled order, a removed line or a restocking refund puts them back, and
the combo shows out of stock when a component runs out (unless that component allows backorders).

## Delivery area filter (order list)

Above the status tabs: **All areas · Inside Dhaka city · Sub-urban Dhaka · Outside Dhaka**. It works inside every
status tab and the tab counts follow it. WooCommerce → Orders gets the same filter as a dropdown (HPOS and legacy).
The area comes from the order's `_bdsa_zone` (written by BD Smart Address at checkout and by the New order form);
older or REST orders get it worked out once from district / thana, the city line, the shipping method name, then the
delivery charge. Turn it off in Settings → General.

## Store & Offers (Settings → Store & Offers)

Everything is off or empty until it is set, so a new site changes nothing.

- **Add-on at checkout:** one product shown above the order button with a tick box, at its own price or a special price.
- **Bundles:** up to 5 sets of products at one total price. The box shows on each product page in the set, or anywhere with `[pg_bundles product="ID"]`. A link `?pg_bundle=N` adds the set and opens the checkout.
- **Past-buyer discount:** a fixed amount off when the phone number on the checkout already has a completed order, with an optional minimum order.
- **Checkout fields and note:** labels and placeholders for name, phone and address, a short note (title, text, delivery line) above the order button, hiding the "added to cart" notice on the checkout, and CSS selectors to hide on the checkout.
- **Product page note:** a calmer look for the product page warning box.

## SEO (Settings → SEO)

Everything is off or empty until it is set. The schema parts add to Rank Math's schema.

- Page language tag, Open Graph locale and schema language.
- 301 redirects (`old-path => /new/`, one per line).
- Reading style (CSS) for chosen pages, and optionally posts and category pages.
- FAQ schema per page: a line `[page-slug]`, then `Q:` and `A:` lines.
- Book schema on product pages, read from the two-column details table in the description (label = field), with custom-field fallbacks, language codes, format and categories to skip (sets).
- Extra Organization details: other names, description, topics, country.
- `/llms.txt` for AI assistants: title, summary, key facts (`{home}`, `{shop}`), live product list with book details and price, chosen pages, blog categories and latest posts.

## Email (Product Glide → Email)

Everything is off until it is set, so a new site changes nothing.

- **Settings:** your own mailbox (SMTP) for every site email — order emails, password resets, campaigns. Presets for Titan, Hostinger, Gmail/Workspace, Zoho, Brevo. The password is stored encrypted and never shown. One From name/address on every mail (most mail servers refuse others), optional Reply-To, a test button.
- **Overview:** delivery health (SMTP on, last test, SPF / DKIM / DMARC / MX read from public DNS), contact counts, site mails sent/failed in 30 days, campaign results.
- **Contacts:** built from orders with the statuses you choose ("Update from orders"); new buyers are added on Completed. Addresses that look fake or mistyped are left out; unsubscribed people are never re-subscribed. Statuses: customer (one-off mails), subscribed (said yes to regular mails), unsubscribed, bounced. CSV export.
- **Campaigns:** subject, preview line, message with tags `{first_name} {name} {brand} {site_url} {optin_url} {unsubscribe_url}`, `{books}` (cards with cover and link of every book this customer bought; combos are opened into their books) and `{book_names}`, fallbacks like `{first_name|friend}`, buttons `[[Text|https://link]]`, blocks `# heading` and `> soft box`. Preview shows a real customer ("Show another customer"); a test to an address on the list uses that customer's own books. Preview, test send, then Start sending: mails go out in small batches every 5 minutes up to a daily limit, with a plain-text part, an unsubscribe link and one-click List-Unsubscribe headers. Report: sent, opened, clicked, said yes, unsubscribed, failed. Three failures in a row pause the campaign.
- **Campaign mailbox (optional):** campaigns can go from a second mailbox (own address, password, From name, Reply-To; server defaults to the main one), so order emails keep their own mailbox. Each mailbox has its own test button.
- **Sent log:** the last 100 site emails with result (kept 90 days).
- Links in mails: `?pg_mail=o` (open), `c` (signed click redirect), `y` (yes to regular mails, confirm button), `u` (unsubscribe, confirm button; RFC 8058 one-click POST).
