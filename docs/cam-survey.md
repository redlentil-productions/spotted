# North American zoo cam survey (Dec 2026)

A search for public zoo and aquarium cams in the US, Canada and Mexico, and which ones Spotted uses.
Every cam added from it starts with `"trial": true`: it is watched and its detections are stored, but
nobody is emailed. Review each one's detections and draw `ignore` areas before taking it off trial.

## How the search was done

- **Ozolio's public directory** (`ozolio.com/explore`): all 183 cams it lists were read. 40 are at
  zoos, aquariums or animal refuges in North America.
- **Zoo and aquarium cam pages:** the cam pages of about 40 AZA zoos and aquariums were loaded in a
  browser and their players identified. Zoos with no cam page found in searches were not checked one by one.
- **Aggregators** (EarthLive, EarthCam, Mangolink and similar) list almost only YouTube streams.

What counts as allowable: a public, unrestricted image or stream that the zoo publishes for anyone to
watch, with no sign-in, token or domain lock. Each provider was checked for restrictions:

- Ozolio: `ses.api?cmd=init` was called with another site as the page, and it answered for every embed.
- IPCamLive: the cam's stream state has `domainlockenabled`. It's `0` for every cam used, and the
  `ipcamlive` source checks it on every run and skips a cam that turns the lock on.
- HLS: the playlists needed no token, cookie or referrer.
- Camzone: the preview image and HLS playlist needed no token or referrer, even behind the "secure player".

## Added (trial)

| Zoo | Cams | Source |
| --- | --- | --- |
| Bronx Zoo | lemurs (Madagascar!), gorillas ×2, sea lions, giraffes | Ozolio directory |
| New York Aquarium | sea lions, sea otters | Ozolio directory |
| Elmwood Park Zoo | giraffes and zebras | Ozolio directory |
| Grouse Mountain (refuge) | grizzly bears ×4 (habitat, pond, yard, den) | Ozolio directory |
| Louisville Zoo | Glacier Run (polar bears), meerkats, black-footed ferrets | Ozolio directory |
| Toledo Zoo | brown bears, Australian lizards | Ozolio directory |
| New England Aquarium | penguins | Ozolio directory |
| Clearwater Marine Aquarium | sea turtle pool | Ozolio directory |
| Pittsburgh Zoo | penguins | Ozolio directory |
| The Living Desert | African savanna, rhinos | Ozolio directory |
| Stone Zoo | wolves, cougars | Ozolio directory |
| Franklin Park Zoo | gorillas (cam 2) | Ozolio directory |
| Georgia Aquarium | sea otters, belugas, puffins, penguins, sea lions | Ozolio embeds |
| Smithsonian's National Zoo | giant pandas ×2, lions, elephants, cheetahs ×2, naked mole-rats | HLS (Wowza) |
| Houston Zoo | chimpanzees, elephants, flamingos, giraffes, gorillas, giant otters | HLS (Ant Media) |
| El Paso Zoo | giraffes, meerkats, orangutans ×2, sea lions, penguins ×2 | HLS |
| Tennessee Aquarium | penguins, river otters | HLS (Wowza) |
| Maryland Zoo | watering hole, elephants, giraffes, lions, penguins | IPCamLive |
| Sedgwick County Zoo | penguins, elephants ×2 | IPCamLive |
| San Diego Zoo | orangutans and siamangs, baboons, giant pandas, hippos, koalas, penguins, polar bears | Camzone |
| San Diego Zoo Safari Park | elephants, giraffes, lions, tigers, condors, burrowing owls ×2, platypuses ×2 | Camzone |
| SeaWorld San Diego | penguins, sea otters | Camzone |
| Lincoln Park Zoo | lions | Twitch (`zoolifelions`) |

Notes on these:

- **Houston:** the HLS URLs follow Ant Media's standard layout (`/live/streams/<id>.m3u8`). The
  server is on port 5443, which the development environment's proxy can't reach, so they are
  untested. Check the first runs' logs; the rhino and leafcutter ant pages had no player.
- **San Diego Zoo, Safari Park:** after dark the cams replay that day's footage, so their camera hours
  end at 16:30. The red panda cam is marked pre-recorded and was left out.
- **Grouse Mountain:** the bears hibernate from about December to April, in view of the den cam.
- **Lincoln Park Zoo:** its other cams are on Zoolife (sign-in required). The lions are also on a free
  Twitch channel, which is what's used.
- Several cams were offline or dark when first checked in the evening (Bronx gorillas cam 2,
  Louisville ferrets, Tennessee otters, most Maryland and Sedgwick cams). The watcher skips them while
  they're off.
- **Turned off and hidden on Dec 14** after the first runs (`"enabled": false`, `"hidden": true`):
  - Images frozen in every run: Pittsburgh cheetahs and penguins, Bronx giraffes and gorillas cam 2
    (black), Grouse Mountain habitat and yard, and the San Diego Zoo pandas.
  - Offline in every run: the Tennessee otters (stream URL 404) and, according to IPCamLive's stream
    status, the Sedgwick elephants ×2 and the Maryland watering hole.
  - The Georgia Aquarium puffin cam now never alerts (`busy`): its kelp sways in every frame.
  - Turn a cam back on once its feed changes between runs again.
- Camera hours are estimates from each zoo's winter opening hours. Check them against the zoos' sites.

## Listed without alerts (Dec 2026)

Some feeds that can't be watched are still on the home page as links, marked "No alerts" (`"alerts": false`
in `cams.json`). Visitors can hide them. They start on trial, which changes nothing for them on the site since they never alert.

| Zoo | Cams | Why there are no alerts |
| --- | --- | --- |
| Monterey Bay Aquarium | sea otters, African penguins, jellies, moon jellies, kelp forest, coral reef, sharks, open sea, aviary, spider crabs | YouTube (its page refuses automated requests, so the player wasn't confirmed; the earlier survey found YouTube). The Monterey Bay scenery cam was left out. |
| Aquarium of the Pacific | Magellanic penguins (above and underwater), Shark Lagoon, Tropical Reef, Blue Cavern, Coral Predators | YouTube (explore.org) |
| Seattle Aquarium | sea otters | YouTube |
| Saint Louis Zoo | Penguin & Puffin Coast; a cam that switches daily between polar bears, grizzlies and sea lions | YouTube |
| Zoo Miami | MeerKam, Flamingo Cam | EarthCam |
| Great Plains Zoo | black bears, coastal brown bears | Zoolife |
| Lincoln Park Zoo | Japanese macaques, Jamaican iguanas, Free Flight (bird house) | Zoolife. Its lions are watched through Twitch. |
| Buttonwood Park Zoo | red pandas | IPCamLive locked to the zoo's site. The cam page didn't load when checked. |
| Toledo Zoo | seals and sea lions, Africa! savanna, river otters, red pandas | Ozolio embeds locked to the zoo's site |
| Georgia Aquarium, Tennessee Aquarium, Toledo Zoo, New England Aquarium | Ocean Voyager; Secret Reef, Lake Sturgeon; Pacific Reef (`EMB_YQCM0000134E`); Giant Ocean Tank (`CID_KSZV00001A6F`) | Fish tanks: always moving |

Not listed: Oregon Zoo (no live cams now, only YouTube playlists) and Toronto Zoo (its site was down when
checked; its cams are on Zoolife). New York Aquarium's fish tank (Canyon's Edge) could be added once its Ozolio ID is looked up.

Toledo Zoo's own cam page (toledozoo.org/live) has seven Ozolio embeds. Five are locked to the zoo's
site (`ses.api` answers 403 for spotted.lentil.red, 200 for toledozoo.org) and aren't in Ozolio's public
directory, so they're listed without alerts, linking to that page: Pacific Reef, seals and sea lions,
Africa!, river otters and red pandas. The Australian lizards (`CID_SGBI00001984`, public) are watched, on
trial. The brown bears were already watched as `CID_PUPL0000198E`.

## Left out

| Zoo or cam | Why |
| --- | --- |
| Fish and reef tanks (Toledo, New England Aquarium, NY Aquarium Canyon's Edge, Georgia Aquarium Ocean Voyager, Tennessee Aquarium Secret Reef and Island Life, Lake Sturgeon) | Fish move constantly, so every run would be a detection. |
| Bronx Zoo JungleWorld, Sea Bird Aviary, Treetop | Offline when checked; JungleWorld and Treetop have no single animal. |
| Grouse Mountain Lower Pond, Outpost | Lower Pond's poster was months old; Outpost is a scenery cam. |
| Oakland Zoo mountain lion cub rescue (`NNTE000013DA`) | Offline. |
| BC SPCA Wild ARC rehab cams, humane society cat rooms, falcon and heron nests | Not zoos. State wildlife agency cams are noted below for later. |
| Zoo Miami (flamingos, meerkats) | EarthCam, whose terms restrict reusing its streams. |
| Toronto Zoo, Great Plains Zoo, Lincoln Park Zoo's other cams | Zoolife: sign-in required. |
| Monterey Bay Aquarium, Aquarium of the Pacific, Seattle Aquarium, Oregon Zoo, Saint Louis Zoo | YouTube, which Spotted doesn't support. |
| Cheyenne Mountain Zoo giraffes | CamStreamer embeds, offline when checked. Recheck during zoo hours. |
| Alaska Zoo polar bear | Hosted by a local ISP's player (streamology.tv); not checked. |
| National Aquarium | All its cams are down for maintenance. |
| Vancouver Aquarium | Its site refused automated requests. |
| Memphis Zoo, Zoo Atlanta | No live cams found (their panda cams ended when the pandas went back to China). |
| San Diego Zoo red pandas | Pre-recorded. |
| Buttonwood Park Zoo | IPCamLive with a domain lock. |
| Mexican zoos | No public cams found. |

## For later: state wildlife agency cams

Not added yet. `cams.json` now calls zoos "sites", so an agency can be listed as a site like any zoo.
Whether these cams would need detection settings or `ignore` areas at all is undecided.

**Pennsylvania Game Commission** ([wildlife cams page](https://www.pa.gov/agencies/pgc/wildlife/wildlife-viewing/wildlife-cams.html)),
streamed by HDOnTap. Checked Dec 12, 2026, at night:

| Cam | HDOnTap page | Snapshot name | Notes |
| --- | --- | --- | --- |
| Farm Country bald eagles (Lancaster County) | `stream/795150` | `hdontap_lancaster-eagles_ptz-cam-HDOT-multicam` | Worked: 500×281, refreshed about every 2.5 minutes. A second camera's snapshot (`…_4k-cam-HDOT-multicam`) timed out. |
| Hanover bald eagles (near Codorus State Park) | `stream/204942` | `hdontap_hanover-eagles_upper-ptz-cam-HDOT-multicam` | Worked (upper camera). The main nest camera (`hdontap_hanover-eagles_pov_video`) had no snapshot that loaded. |
| Snow geese (Middle Creek) | `stream/387619` | `pagc_snow-geese_ptz-CUST` | Worked: 640×360. |
| Elk | `stream/228253` | — | No stream on the page when checked; the page says the season began Aug 1 with no end date set. |

- Snapshots: `https://portal.hdontap.com/snapshot/<name>`. The name is in the stream page's player settings
  (`previewImg`, or `previews` for multi-camera pages). `portal.hdontap.com/robots.txt` disallows everything
  except `/snapshot/`. They refresh more slowly than a burst, so a source would need `slow = True` (like Twitch).
- Each page also has a full-resolution HLS URL on `live.hdontap.com`, but its token expires 12 hours after the
  page loads, so it would have to be re-read from the page each run. That host isn't on the dev allowlist.
- Images carry a burned-in "LIVE" badge and a timestamp that changes every frame. The cams run 24 hours, in
  night vision (no color) after dark, and the eagle nests are active from about December to July.
- HDOnTap offers a public embed page for each stream (`…/embed/`); no domain lock was seen. Their terms of
  service weren't found.

**Minnesota DNR** runs a seasonal EagleCam and FalconCam on its own site and YouTube. Not checked:
`dnr.state.mn.us` redirects to `www.dnr.state.mn.us`, which isn't on the dev allowlist.
