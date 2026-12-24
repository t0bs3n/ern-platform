# The atlas: mockup for release 9

The pre-alpha of the atlas as it stood online at https://atlas.esportsresearch.net on 24 December 2026. It is the specification for look, wording and behavior of release 9, like the rest of `docs/mockup/`.

| File | What it is |
|---|---|
| `index.html`, `atlas.css`, `atlas.js` | The page, its styles and its behavior. The contact address was replaced by the board's. |
| `topics.json` | The 20 topics (full name, short name, one sentence) with their themes, the themes that belong to no single topic, the seven methods and the nine types. |

**Not in this folder, on purpose:** the data files (`data/meta.json`, `data/works.json`, `data/links.json`), because they hold names of real researchers and this repository is public, and d3 7.9.0, which comes with its own task. Tests and seeders use invented people and works.

## The data files the page reads

`meta.json` is an object:

| Key | Content |
|---|---|
| `topics` | list of `[full name, short name, sentence]` |
| `terms` | list of `[theme, number of its topic, or -1]` |
| `methods`, `types` | lists of names |
| `countries` | list of `[code, name, x, y]`, x and y on the map |
| `people` | list of `[name, institution, x, y]`, people with at least three works; those with at least four have a place in the drawing |
| `links` | list of `[person, person, works together]` |
| `rel` | list of `[topic, topic, strength]` |
| `layout` | two drawings of the topics (wide and phone): `w`, `h`, and `p` with `[x, y, radius]` per topic |
| `world` | country code to the outline of the country (SVG path) |

`works.json` is a list. One work is a list of: title, year, authors (short), venue, address, citations, type, reviewed (1 no, 2 yes), open access (0 or 1), topics, themes, method (-1 if unknown), countries, people.

`links.json` has one entry per work, in the same order: the works of the collection it cites, and the works most like it.

Size on 24 December 2026: 9,886 works, 3.1 MB, about 1 MB compressed.

`map.json` holds the places of the topics in the drawing (`layout`), the outlines (`world`) and the countries with their places (`countries`), taken from the pre-alpha. It holds no person. Where the outlines come from is not known yet: R9-01 finds out or replaces them.
