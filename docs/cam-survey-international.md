# International zoo cam survey (Dec 2026)

A search for public zoo and aquarium cams in English-speaking countries outside North America (the UK,
Ireland, Australia, New Zealand, South Africa, Singapore, India and Hong Kong), and which ones Spotted uses.
It repeats the method of the North American survey (`docs/cam-survey.md`), with the same rules: only a
public, unrestricted image or stream with no sign-in, token, domain lock or bot check, and no YouTube.
Every cam added starts with `"trial": true`.

**Result: one cam added.** Nearly every zoo outside North America that still has live cams streams them
on YouTube or through Streamdays, and Streamdays puts a Cloudflare bot challenge in front of every embed.

## How the search was done

- **Ozolio's public directory** (`ozolio.com/explore`): all 181 cams were read (the first page plus
  `explore_list_more` sections 2–7). The only cams outside North America are seaside and harbor views in
  Cornwall, Wales, the Isle of Man and Ireland. There are no zoo, aquarium or wildlife-park cams.
- **Zoo and aquarium cam pages:** the sites of about 45 zoos, aquariums and wildlife parks were loaded in
  Playwright, logging iframes and media requests. Where a site had no obvious cam page, its sitemap was
  searched for webcam, live-cam and live-stream pages.
- **Aggregators:** Mangolink's UK, Australia and New Zealand pages and CamStreamer's gallery were checked;
  every zoo entry embeds YouTube. Webcamtaxi's country pages returned no listings.
- Web searches for each country, and for India, Singapore and Hong Kong in particular.

## Added (trial)

| Zoo | Cams | Source |
| --- | --- | --- |
| Marwell Zoo (Winchester, England) | flamingos | HLS (Wowza on `stream.wildlifestreaming.io:8443`) |

- Marwell's page requests `playlist.m3u8` directly, with no token, cookie or query string. The server
  is on port 8443, which the development environment's proxy can't reach (the connection is reset),
  so, like Houston, the cam is **untested**. Check its first runs' logs. Marwell's page used to list
  penguin and aquarium cams too, but only the flamingo cam is on it now.
- Camera hours: 10:00–16:00 Europe/London (Marwell's winter hours; it opens at 10:00 all year, and closes
  later in summer). This is 05:00–11:00 in New York, so **the cron window now starts at 05:00 Eastern**
  instead of 08:30 (Beardsley). The trigger compares each zoo's hours in its own time zone, so no code
  change was needed. Every further zoo in Europe or Australasia will widen the window the same way: an
  Australian zoo open 09:00–17:00 in Sydney is open 17:00–01:00 in New York.

## Left out

### Providers

| Provider | Zoos using it | Why |
| --- | --- | --- |
| **Streamdays** (`live.streamdays.com`) | Edinburgh Zoo (penguins, tigers, lions, giraffes, rockhoppers), Dudley Zoo, Cotswold Wildlife Park (meerkats, penguins, lemurs), Blair Drummond Safari Park (2 cams), and formerly Chester Zoo, Newquay Zoo and Living Coasts | Every embed answers with a Cloudflare bot challenge (`cf-mitigated: challenge`) and is served with `Cross-Origin-Resource-Policy: same-origin`. Getting past a bot check is a restriction we don't work around. Like Buttonwood Park Zoo, these zoos could be asked to take part later. |
| **YouTube** | Dublin Zoo (savanna, elephants, penguins, sea lions), Auckland Zoo, Zoos Victoria (Melbourne Zoo penguins and butterflies, Werribee lions), Fota Wildlife Park, Australia Zoo, SEA LIFE Sydney and Sunshine Coast, and the YouTube channels of Paignton, Edinburgh, Perth and Taronga | Spotted doesn't support YouTube. |
| **CamStreamer** (`camstreamer.com/live/...`) | Werribee Open Range Zoo lions, Lone Pine Koala Sanctuary | The gallery's embed pages are wrappers around a YouTube embed. |
| **Zoolife** | Lone Pine Koala Sanctuary, Northumberland Zoo | Sign-in required. |
| **SkylineWebcams** | Lone Pine Koala Sanctuary | A commercial webcam network that restricts reusing its streams (like EarthCam). |
| **Facebook videos** | SEA LIFE Sydney and Sunshine Coast "live streams" | Recorded videos, not live cams. |

### Zoos and aquariums

| Zoo or aquarium | Why |
| --- | --- |
| ZSL London Zoo, ZSL Whipsnade Zoo | No live cams; the Whipsnade page records lockdown-era streams. The site blocks automated browsers (Cloudflare). |
| Edinburgh Zoo koala cam | No player on the page (just a YouTube link). The pandas left in 2023. |
| Chester Zoo | No live cams now; its last listed cams were on Streamdays. |
| Paignton Zoo, Newquay Zoo | No live cams on their sites (Paignton links only to YouTube). Living Coasts closed in 2020. |
| Belfast Zoo | No live cam found. Its site (`belfastcity.gov.uk/zoo`) couldn't be added to the environment's network allowlist. |
| Twycross, Bristol Zoo Project, Yorkshire Wildlife Park, Highland Wildlife Park, Blackpool Zoo, Longleat, The Deep, National Marine Aquarium | No live cam pages found on their sites or in their sitemaps (Highland lists only past online events; Longleat refused automated requests). |
| Taronga Zoo | Taronga TV has ended: its address redirects to a documentary page. Its cams were on YouTube. |
| Adelaide Zoo, Wellington Zoo | Their sites blocked automated requests (Cloudflare challenge, 403), and searches found no current cams. |
| Perth Zoo | The giraffe cam listed by aggregators is gone; the listing now links to Perth Zoo's YouTube channel. |
| National Zoo & Aquarium (Canberra), Currumbin Wildlife Sanctuary, Orana Wildlife Park, Kelly Tarlton's | No live cams on their sites. |
| Lone Pine Koala Sanctuary | YouTube (through CamStreamer), Zoolife and SkylineWebcams only (see above). Its own site couldn't be added to the network allowlist, so the `koala.tv` page wasn't read. |
| Mandai (Singapore Zoo, River Wonders, Bird Paradise) | No live cams now. River Wonders' 2021 panda cam has ended. |
| Johannesburg Zoo | Site down (502) when checked; searches found no cams. |
| Two Oceans Aquarium, uShaka Marine World | No live cams on their sites. |
| Ocean Park Hong Kong, Indian zoos (Delhi, Mysore, Nehru) | No public cams found. |
| Africam, WildEarth, explore.org's African cams, penguin and albatross colonies in New Zealand, Phillip Island | Wild animals at game reserves and colonies, not zoos, and almost all on YouTube. |
| Fish and reef tanks | Fish move constantly, so every run would be a detection. |

## Rechecking

- If Streamdays drops its bot challenge, the UK would gain more than 15 cams. Check by fetching an embed
  such as `https://live.streamdays.com/xb1u3eln` (Edinburgh penguins) without a browser.
- Marwell's page names penguin and aquarium cams in its description; recheck it for new players.
