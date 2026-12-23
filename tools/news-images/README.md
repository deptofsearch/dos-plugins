# News hero images

Draws the hero images for the news posts on the For Sale By Owner sites. Nothing here ships in a plugin ZIP.

Each story in `stories.json` gets one 1600x900 JPEG, in one of three looks:

| `look` | What it is | Needs |
|---|---|---|
| `front-page` | A newspaper on a desk with house keys and coffee | `headline` (about 28 characters; `headlineSize` shrinks a longer one), `body` (a few sentences from the post) |
| `news-desk` | A TV news graphic, best for a number | `headlineLines` (2 or 3 short lines), `strip` |
| `news-rack` | A sidewalk news rack, with the scene behind it matched to the story | `headlineLines` (exactly 2) |

Every story also needs `slug` (the post's slug), `scope` (the label, such as National or LA County), `date`, `alt` and `scene`: `house`, `condo`, `street`, `coast`, or `billboard` (with `sceneText`, a short top line and a line of about 9 characters). To add a scene, write a `scene_...` function in `news_images.py`; its subject belongs between x 690 and x 1470, clear of the rack.

Use only facts from the post, and look at every image before it goes on a site.

## The trimmed area

The site's theme trims a post's hero image to 978x400, so it cuts 123px off the top and bottom of a 1600x900 image. The category page trims it to 340x250, which cuts 188px off each side. Anything that must be read stays between y 125 and y 775, and between x 190 and x 1410. The full image still goes to social shares.

## Run

Needs Python 3 and Node.

```
npm install
npm run build
```

Images land in `build/`, which git ignores. Set `CHROME_PATH` to use an installed Chrome instead of Playwright's Chromium. To redraw one story, pass its slug to `news_images.py` and then `render.js`.

## Put them on a site

Finished images go on the `news-image-files` branch, which holds only images and is never merged. The n8n workflow "FSBO - Set Post Image" fetches each one from there, adds it to the site's media library with its `alt`, and sets it as the post's featured image.
