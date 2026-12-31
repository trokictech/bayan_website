# Simply Bayan preview

GitHub Pages builds the `main` branch with Jekyll at [bayan.trokic.tech](https://bayan.trokic.tech/). Each route keeps its own `index.html` for content. Jekyll combines it with the shared templates before publication. Keep generated files out of Git and leave `.nojekyll` absent.

## Where to edit

| Change | Source |
| --- | --- |
| Main menu, footer links and order | `_data/navigation.yml` |
| Shared layout, metadata, logo and calls to action | `_layouts/default.html` and `_includes/` |
| Typography, colors, navigation, responsive layout and common controls | `styles.css` |
| Styles and scripts for each page type | `_data/assets.yml` |
| Photo files, dimensions and alternative text | `_data/photos.yml` |
| Testimonial excerpts and full stories | `_data/testimonials.yml` and `_includes/testimonials.html` |
| Coaching principles and how they apply in a session | `_data/method.yml` |
| Coaching packages, totals in USD and external booking destinations | `_data/offers.yml` |
| Rescheduling, late arrival and refund time limits | `_data/policy.yml` |
| Email, live domain, guide signup and search visibility | `_config.yml` |

Edit Jenny’s approach and the meaning of Bayan in the homepage `index.html`. Her story and Islamic foundation are in `about/index.html`. The session, faith, pricing and package sections live in `coaching-for-women/index.html`. Its `hero.jumps` link to section IDs. The separate Google Ads page uses `_data/campaign.yml` and the sections in `_includes/campaign/`.

For a new article, copy an existing article under `resources/`, set its `topic` and choose a unique `order`. Set `related_article` to the folder name of a relevant article. Use a plain `<h2>` for each section after the introduction. The contents links and Resources library update automatically. Keep existing section order stable where other pages link to numbered sections.

Free calls and package purchases open in a shared dialog. The preview portal serves `checkout.php?flow=call` and `checkout.php?flow=buy`. Older discovery bookmarks open the dialog on Home. Calls use the same sample calendar as coaching sessions. Each 30-minute call holds one slot without requiring an account or using credits. The coach can cancel it from the dashboard.

Returning clients, `/client/` and old prepaid bookmarks go to the separate Hostinger preview configured as `remaining.url` in `_data/offers.yml`. The pricing buttons pass the session count to the purchase dialog. Clients sign in or register, giving their age once. They review their selection and choose “Simulate payment” to credit their account immediately. The checkout uses short-lived, single-use form keys across the two domains. Only “View my sessions” opens the signed-in dashboard. Deploy `_portal/` separately from Jekyll. Keep client data and credentials out of Git and the static site.

The guide form supports a dialog and loads only on request. In Reach, “Simply Bayan - Free guide” redirects to `https://bayan.trokic.tech/assets/free-guide.pdf`. Its “Hostinger AI Builder free guide form” tag feeds the existing “Free Guide Sign Up” segment. When changing domains, review the form redirect, PDF links on page 8, the checkout frame origin in PHP and JS, and the preview privacy notices.

Retired URLs use `_layouts/redirect.html` with a `destination` or an `offer` key and optional `fragments` for old bookmarks. Fragment targets can be local URLs, offer keys or `request-time` to email Jenny about availability. Link directly to current pages internally. Update `REDIRECTS` in `scripts/check_site.py` when changing destinations.

## Check locally

Use Jekyll 3.10.0 and Python 3. Run from the project root.

```sh
jekyll build --safe
python scripts/check_site.py _site
python -m http.server 4000 --bind 127.0.0.1 --directory _site
```

Open [the generated preview](http://127.0.0.1:4000/). The check compares all routes, headers, footers, release versions, metadata, IDs, local URLs and assets. Test mobile navigation and any changed interaction before pushing. Guide signup is live. Submitting a refund request on the hosted preview emails Jenny. Use the isolated tests to exercise notifications.

## Client portal preview

Use PHP 8.3+ with PDO SQLite and Python 3. From the repository root, run the following checks and build the upload.

```sh
php _portal/tests/ledger.php
python _portal/tests/flow.py
python _portal/package.py
```

Deploy the contents of `_site/portal/portal.zip` directly at the temporary site's `public_html` root. Keep the sibling `private` directory holding SQLite data outside the web root. Only the setup code's hash goes into the archive. Keep the local `_portal/private/coach-setup.txt` confidential. The coach uses it once to choose a password. Each account gets a single-use recovery code to save privately.

Test with fictional adults only. **Next available** shows the first six open dates. **Calendar** shows all months with availability. The temporary Hostinger preview adds sample weekday times in Pacific time from two days ahead through day 90. Jenny can remove samples or add her own times. The window extends daily unless coach-created slots exist. Keep this test database separate from any live calendar.

Use **Add more sessions** to simulate another purchase in a dialog on the dashboard. Clients can schedule immediately after a simulated purchase without entering card details or waiting for approval. Each scheduled hour reserves one credit from the oldest available package. Cancelling at least 12 hours ahead releases the credit. After the start time Jenny records completion or forfeiture. The preview does not sync orders, send reminders or reserve Zoom meetings. Keep live purchases separate until these integrations are ready.

Signing in or registering from a call confirmation links that call immediately. Separate registration does not verify email ownership. Under **Upcoming sessions**, choose **Link a guest booking** to request a real email with a single-use code for a matching upcoming call. The code expires after 10 minutes or five failed attempts. The local test server captures it in `private/discovery-mail.log`. For test addresses without inboxes, the coach can verify the client separately and link a matching account under **Upcoming discovery calls**. **Previous sessions** lists past linked calls and coaching history, newest first.

Clients and the coach can change their password or sign-in email under **Account settings**. Both require the current password. Changing the email sends a real verification code to the new address. Local tests capture it in `private/email-mail.log`. Link any guest booking before changing the email. Either change replaces the recovery code and signs out other devices. Jenny’s public contact and refund address stays the same.

Purchase history accepts requests for available sessions within 30 days. Keep REFUND_DAYS in ledger.php aligned with _data/policy.yml. Each request appears on the coach dashboard and triggers a preview email to the coach. Clients can withdraw requests. No money or credits change. The local PHP test server captures mail in private/refund-mail.log.
