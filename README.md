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
