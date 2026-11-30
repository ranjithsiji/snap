# Comparisons with other jury tools

Two existing tools were read while building this one: wlxjury and Montage.
Each section records where the designs agree, where this project differs and
why, and what is worth taking — so the design choices here are traceable to
something real.

# WLX Jury Tool

Notes from reading [wlxjury](https://commons.wikimedia.org/wiki/Commons:WLX_Jury_Tool)
(Scala/Play, `intracer/wlxjury`) — the tool this project's screenshots came
from. Recorded so the design choices here are traceable to something real.

## Where the designs agree

**Round-robin distribution.** Their `DistributeImages.newSelection` deals
image *i* to jurors `(i + j) % jurorCount` for `j` in `0 until distribution`.
`AssignmentService::allocate` does the same rotation, then breaks ties by
current load so an uneven `images × quorum ÷ jurors` split stays balanced.

**"Everyone sees everything" mode.** Their `distribution = 0` assigns every
image to every juror. Our `quorum = 0` resolves to the active juror count,
which produces the same allocation.

**Round chaining by criteria.** Their `prevSelectedBy`, `prevMinAvgRate` and
`topImages` map onto our `DerivationCriteria` fields `minAcceptCount`,
`minAverageScore` and `topN`.

**Import-time filters.** Their `minMpx` / `minImageSize` correspond to our
`disqualifyByResolution` + `minResolutionPixels`.

## Where this project differs, and why

**Votes are separate from assignments.** In wlxjury a `Selection` row is
both the assignment and the vote: `rate = 0` means "assigned, not yet
judged", `-1` rejected, `1` selected. Here `ImageAssignment` and `Vote` are
distinct tables.

The split costs one extra table but buys three things: an unjudged image is
the *absence* of a vote rather than a magic zero, so `COUNT(votes)` is
directly the quorum check; rating rounds do not have to reserve 0 as a
sentinel inside their 1..N scale; and a juror seat can be handed to someone
else by transferring votes without disturbing the allocation.

**Disqualification is recorded, not filtered.** wlxjury filters images out
of a round before they are ever stored. We store them with
`isDisqualified` and a human-readable reason, so a coordinator can see
exactly what was excluded and why, and re-run the rules after editing them.

**Campaign-level image pool.** wlxjury fetches from Commons per round. Here
the campaign imports once into `campaign_image` and rounds select from that
pool, so a multi-round contest hits the Commons API once rather than per
round. Verified against a real category: 6,658 images in ~2m37s.

**Spillover.** wlxjury's allocation is fixed. Ours prefers a juror's own
assignments but lets them pick up images still short of quorum once their
list is done, so a round is not blocked by one juror going quiet.

## Ideas worth taking from wlxjury

Not implemented here yet; noted as genuinely useful:

- **Comments-only rounds** (`Rates(0, "Comments only")`) — a discussion pass
  with no scoring at all.
- **Per-criteria rating** (`hasCriteria`, `CriteriaRate`) — scoring an image
  on several axes rather than one number.
- **Half-star ratings** (`halfStar`).
- **`excludeCategory`** — subtracting a Commons category from the source, a
  neat way to drop previously-used images.
- **Rating scales up to 20** (`rateRounds = 3 to 20`); we cap at 10.
- **Region and monument filters** — specific to WLM's monument database.
- **`optionalRate`** — whether unrated images count against a juror's
  average, which changes how `numberOfJurorsForAverageRate` is computed.

# Montage

Notes from reading [Montage](https://commons.wikimedia.org/wiki/Commons:Montage)
(Python/Clastic and SQLAlchemy, with a Vue 3 frontend; `hatnote/montage`),
the jury tool most Wiki Loves campaigns use today. Read from its endpoint
modules (`admin_endpoints.py`, `juror_endpoints.py`, `public_endpoints.py`),
its data model (`rdb.py`) and its `TODO.md`.

## Feature by feature

What Montage offers that this project did not have when it was read, and
where each stands now.

| Feature | In Montage | Here | Status |
|---|---|---|---|
| Juror flags an ineligible image, with a reason; organizers review them | `POST /juror/round/<id>/<entry>/flag`, `GET /admin/round/<id>/flags` | Flag button on the voting screen; Flagged tab in the round's Image review panel | Done |
| Disqualify or requalify one image by hand, and list the disqualified | `/<entry>/disqualify`, `/requalify`, `/disqualified` | Image review panel: Disqualified tab and search by file name; the rules leave a manual decision alone | Done |
| Disqualify by file type | `dq_by_filetype`, `allowed_filetypes` | Round file setting, JPEG, PNG, TIFF and WebP by default | Done |
| Public results report for a finished campaign, published and unpublished by its organizers | `publish_report`, public `/campaign/<id>` | Public page at `/results/<campaign>`, with an index at `/results`: a stored snapshot, published from the campaign page, juror comments optional | Done |
| Juror comments on votes and ranks | `review` on votes | Comment box on the voting screen and the ranking board; shown in results and the CSV | Done |
| Translations | vue-i18n, 28 languages via translatewiki.net | English only, strings in the templates | Not yet |
| A campaign's own audit log | `GET /admin/campaign/<id>/audit` | Activity panel on the campaign page for its organizers; entries carry their campaign | Done |
| Look up a file by name | public `/entry/<filename>` | Public File lookup page at `/files`; organizers also see their unpublished campaigns, with each round's standing | Done |
| CSV import with metadata, active-user list, frontend error log | `gistcsv` import, `/maintainer/active_users`, `/logs/feel` | File-list URL covers the import; the rest is not needed | Skipped |

## Where the designs agree

**Rounds with a voting method.** Montage's `vote_method` (yes/no, rating,
ranking) and `quorum` match ours; its rounds move active → paused →
finalized as ours do, and a round is advanced from the last by threshold
(`advance_round`), as `RoundDerivationService` does.

**Disqualification rules per round.** Its round config switches —
`dq_by_upload_date`, `dq_by_resolution`, `dq_coords`, `dq_organizers`,
`dq_maintainers`, jurors' own uploads — map one for one onto
`RoundFileSettings`, as do `show_link`, `show_filename` and
`show_resolution`.

**Skip and favourite.** Both let a juror defer an image and mark
favourites.

## Where this project differs, and why

**No pre-generated task table.** Montage creates a `Task` row per juror per
image when a round opens and rewrites them (`reassign_tasks`) whenever the
jury or quorum changes; its own TODO wants to replace this with a status
column. Here an assignment says who an image was dealt to, the next image
is chosen by query, and spillover lets a juror pick up work an absent one
left — so changing the panel does not mean rebuilding the round.

**Jury seats.** Montage swaps jurors by reassigning their open tasks. Here
a seat passes to the new juror with the votes already cast on it, and the
new juror is told what they inherited.

**A real final meeting.** Montage's last round is a ranking round. Here the
jury meeting keeps every juror's proposal side by side, records disputes
as opinions jurors can endorse, and is finalized and reopened by an
organizer.

**Hierarchy.** Montage has series, campaigns and per-campaign
coordinators. Here projects, campaigns and rounds each carry scoped
grants — admin, lead, organizer, jury — checked against the specific
project or campaign rather than a global flag.

**Disqualification by hand survives the rules.** Montage marks an entry
with `dq_user_id` when a coordinator disqualifies it. Here an organizer's
decision — either way — is recorded on the image and `reapplyRules()`
skips it, so re-saving the file settings cannot undo it.

## Taken from Montage

- **Juror flags** (`/juror/round/<id>/<entry>/flag`, `Flag`): a juror
  reports an ineligible image with a reason; organizers see the flagged
  images and disqualify or keep each one. Ours keep the flag after it is
  resolved, with who resolved it and how.
- **Manual disqualify and requalify** (`/disqualify`, `/requalify`,
  `/disqualified`), with a search by file name.
- **Disqualify by file type** (`dq_by_filetype`, `allowed_filetypes`),
  defaulting here to JPEG, PNG, TIFF and WebP.
- **Public results report** (`publish_report`): a page anyone can read,
  with the winners, juror comments if the organizers choose, each round's
  figures, and who ran and judged the campaign. Montage also stores a
  summary at publish time (`RoundResultsSummary`); here too it is a
  snapshot, so reopening a round later does not rewrite the public record.
- **Juror comments** (`review`) on yes/no, rating and rank votes.
- **A campaign's own audit log** (`/admin/campaign/<id>/audit`): each
  activity entry records its campaign, so the campaign page shows its
  organizers that slice of the log. The request's IP stays admin-only.
- **Entry lookup** (`/entry/<filename>`): which campaigns and rounds a file
  was in and how it did. Montage's is public; here the public see only
  campaigns whose results are published, so a lookup cannot leak a running
  round's standings, and organizers see their own campaigns in full.

## Ideas worth taking from Montage

Not implemented here yet:

- **Translations** (vue-i18n, 28 languages via translatewiki.net). Every
  string here is in English inside the templates.
- **Threshold wording** (from Montage's TODO): describe a cut-off in the
  round's own units — "at least two yeses", "an average of at least four
  stars" — rather than as a fraction.
