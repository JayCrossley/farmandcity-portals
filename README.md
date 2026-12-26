# Farm&City portals

Data portals for farmandcity.org. Each folder with a `portal.json` in it is one portal, and the folder's name is its address: `metro-data-board` is https://farmandcity.org/metro-data-board/.

The **Farm&City Portals** plugin on the website watches this repository. It keeps its own copy of each portal and picks up changes by itself, within about five minutes of a push while the site has visitors. There is nothing to upload.

This repository is public, so everything in it can be read by anyone. Keep notes, drafts and private data out. Whoever can push here can change the website.

## Change the words

Words live on a regular WordPress page, not here. In WordPress, open **Pages > Farm&City Metro Data Board**, change the words under a label, and save. The portal shows them in a minute or two.

- That page sits at the portal's own address, so visitors only ever see the portal.
- Each label is a heading with an id such as `words-crashes-headline`. Leave the headings as they are.
- Words in curly brackets, such as `{region}`, are filled in by the portal.
- `(none)` takes a line off. An empty or damaged line shows its original words from `words.json`.
- **Preview** in the editor shows the portal with unsaved words. The page's revisions undo a change.
- Through the website connector: read the page raw, then change only the paragraph under the label. Live changes need Jay's yes.

## Change code or data

1. Edit the files in the portal's folder.
2. Run `node tools/check.mjs`. It finds mistakes the website can't, like a typo in the code.
3. Push to `main`.
4. Open https://farmandcity.org/wp-json/farmandcity-portals/v1/status. It says what is showing and any problem, and asks for a look at GitHub if one is due. In WordPress, the same is under **Tools > Portals**, with a **Check GitHub now** button.

If GitHub is down, or a file is cut off or isn't valid JSON, the site keeps showing the last good version. If the page's code has a typo, browsers get the version before it. Fix it and push again, or `git revert` and push.

`index.html` also works by itself: serve the folder with any web server, and it reads its words from `words.json`.

### Add or change a line of words

1. Add an entry to `words.json`:
   - `key`: small letters, numbers and hyphens
   - `page` and `label`: together, the heading people see on the words page
   - `kind`: `line` (plain text), `text` (one passage, with bold, italics and links), `blocks` (paragraphs and lists) or `pairs` (a list of "Name: meaning" with a fixed number of items)
   - `text`: the original words. HTML is limited to `b i a br p ul ol li`
   - `must`: `true` for lines that can't be taken off, like headlines and button names
2. In `index.html`, use `W('key')` for HTML or `WT('key')` for plain text. A new `{blank}` goes in `FILLS`, or is passed as `W('key', {blank: value})`.
3. After the push, press **Add them to the page** under Tools > Portals, or add the heading and paragraph to the words page.

Changing the `text` of a line that is already on the words page changes nothing on the site, because the page's words win.

## Add a portal

1. Make a folder named for its address, with:
   - `portal.json`: `{"title": "…", "description": "…"}`
   - `index.html`: a whole page, using relative addresses such as `data/x.json` and `img/logo.svg`
   - `words.json`, if its words should be editable, with `W()` and `loadWords()` copied from the Metro Data Board
   - its data and images, in folders. The site takes html, json, geojson, csv, txt, js, css, svg, png, jpg, gif, webp, woff and woff2
2. Check and push. The portal goes live at its address, and its words page is made, by itself.

An address that already belongs to one of the site's own pages is left alone, and Tools > Portals says so.

To take a portal down, add `"offline": true` to its `portal.json`. Deleting the folder doesn't take it down: the last good version stays up.

## The plugin

`plugin/farmandcity-portals/` holds its code. It rarely needs to change. When it does, raise the Version, zip that folder, and upload it in WordPress under Plugins > Add New > Upload Plugin > "Replace current with uploaded".

- Every four minutes at most, it asks GitHub for the newest commit. When that changed, it gets only the changed files, or one zip when there are many.
- The copies are kept in `wp-content/uploads/farmandcity-portals/`, one folder per version. Visitors load files from there, never from GitHub, so GitHub's limits and outages don't reach them.
- Only listed file types are kept, never PHP. Text from a words page is always escaped.
- Deleting the plugin removes its copies. The words pages stay.
