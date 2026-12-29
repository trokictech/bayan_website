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
| Testimonials, story reader and full client stories | `_data/testimonials.yml` |
| Coaching packages, totals in USD and external booking destinations | `_data/offers.yml` |
| Rescheduling, late arrival and refund time limits | `_data/policy.yml` |
| Email, live domain, guide signup and search visibility | `_config.yml` |

For an editorial page, update the `hero` fields and body in its own file. Both campaign pages use `_data/campaign.yml` and the sections in `_includes/campaign/`. A product page selects an offer with its `offer` key. The homepage, session comparison, and booking layouts use the same prices.

For a new article, copy an existing article under `resources/`, update its metadata and choose a unique `order`. Use a plain `<h2>` for each section after the introduction. The article layout builds the contents links and the next article. The Resources and Faith & Mindset lists update automatically. Keep existing section order stable where other pages link to numbered sections.

## Check locally

Use Jekyll 3.10.0 and Python 3. Run from the project root.

```sh
jekyll build --safe
python scripts/check_site.py _site
python -m http.server 4000 --bind 127.0.0.1 --directory _site
```

Open [the generated preview](http://127.0.0.1:4000/). The check compares all routes, headers, footers, release versions, metadata, IDs, local URLs and assets. Test mobile navigation and any changed interaction before pushing. Booking, checkout, guide signup and opt-out still hand off to the live Simply Bayan service. Avoid submitting real transactions while testing.
