# The fixed lists of the atlas

- `topics.json`: 20 topics with their themes, 20 games and genres without a topic, and 7 methods. The key of a topic, theme or method is stored in the database and stands in shared addresses: it never changes, also when the name is reworded. `earlier` is the key of the pre-alpha, before the change to US spelling.
- `map.json`: the places of the topics in the drawing (`layouts`, wide and narrow), the dots of the world map (`dots`, the same as in `public/img/members.svg`) and the countries with their places on it (`countries`, ISO 3166-1 codes).

Places of countries: worked out from the country shapes of Natural Earth (naturalearthdata.com, public domain) in the projection of the dotted map: Equal Earth, scale 186.4, center 500 / 262. A few small ones (for example Malta and Singapore) were placed by hand. The list has every ISO 3166-1 country except Antarctica, plus Kosovo (`XK`).

Only `App\Atlas\Topics`, `App\Atlas\Methods` and `App\Atlas\Countries` read these files.
