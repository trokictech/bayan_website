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

Free calls and purchases use Hostinger appointment checkout links configured in `_data/offers.yml`. Keep the corresponding appointment products visible on the Payment links channel. Coaching & pricing links to `/coaching-for-women/#pricing`, where `_includes/offers.html` renders the three purchase options. Keep `/booking/` as a redirect for old bookmarks only.

Returning clients and old prepaid bookmarks go to `/client/`. Its registration and session history use fictional examples. Changes last only for the page view. Keep real records out of this static build. Live scheduling needs authenticated access, verified purchases and a server-side balance check. Move the paid checkout age question only when registration is live.

Hostinger checkout rejects frames. Shared checkout links request a separate window with a native link fallback. The guide form supports a dialog and loads only on request. In Reach, “Simply Bayan - Free guide” redirects to `https://bayan.trokic.tech/assets/free-guide.pdf`. Its “Hostinger AI Builder free guide form” tag feeds the existing “Free Guide Sign Up” segment. When changing domains, review the form redirect, PDF links on page 8, checkout terms URL and preview privacy notices.

Retired URLs use `_layouts/redirect.html` with a `destination` or an `offer` key and optional `fragments` for old bookmarks. Fragment targets can be local URLs, offer keys or `request-time` to email Jenny about availability. Link directly to current pages internally. Update `REDIRECTS` in `scripts/check_site.py` when changing destinations.

## Check locally

Use Jekyll 3.10.0 and Python 3. Run from the project root.

```sh
jekyll build --safe
python scripts/check_site.py _site
python -m http.server 4000 --bind 127.0.0.1 --directory _site
```

Open [the generated preview](http://127.0.0.1:4000/). The check compares all routes, headers, footers, release versions, metadata, IDs, local URLs and assets. Test mobile navigation and any changed interaction before pushing. Booking and payment links open live Hostinger checkout. Avoid submitting real transactions while testing.
