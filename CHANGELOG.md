# Changelog

Every release of MolMeDB and what it changes. A release adds its section
here before it is tagged: the Release workflow refuses a tag whose version
has no section, and puts the section at the top of the GitHub release.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and versions follow [Semantic Versioning](https://semver.org/).

## [1.6.7] - 2027-01-01

### Security

- Dependencies with known vulnerabilities were updated:
  js-yaml 4.3.2 → 4.3.3 in the frontend's development tools
  (GHSA-2xrw-5p2q-h55j, high severity: a crafted YAML document could
  consume resources without limit).

## [1.6.6] - 2026-12-30

### Security

- Dependencies with known vulnerabilities were updated:
  nette/php-generator 4.2.6 → 4.2.7 (PKSA-x6zg-wxpr-hcw1 /
  GHSA-gf66-crvh-w4mc, high severity: untrusted input could be printed as
  code; the fix in 4.2.6 was incomplete and the advisory now covers every
  version before 4.2.7) and, with it, nette/utils 4.1.6 → 4.1.7
  (PKSA-n1cr-865k-z8y6 / GHSA-hccp-p4jh-xqp3, low severity: quadratic CPU
  use in Strings::toAscii() and webalize()).

## [1.6.5] - 2026-12-29

### Security

- Dependencies with known vulnerabilities were updated:
  livewire/livewire 4.4.9 → 4.4.14 (PKSA-knp3-g5f8-1pwv /
  GHSA-cj62-77f8-5j8p, critical severity: remote code execution through
  paginated components), egulias/email-validator 4.0.5 → 4.0.7
  (PKSA-q5t3-8g8c-p7t9 / GHSA-gqww-hx7q-rvqm and PKSA-vkg8-98zx-4wms /
  GHSA-8fc8-4g95-gg3h, high severity: SMTP command injection through an
  unfolded CRLF and quadratic CPU use on long Unicode domain labels) and
  nette/php-generator 4.2.4 → 4.2.6 (PKSA-x6zg-wxpr-hcw1 /
  GHSA-gf66-crvh-w4mc, high severity: untrusted input could be printed as
  code).

## [1.6.4] - 2026-12-25

### Security

- Dependencies with known vulnerabilities were updated:
  openspout/openspout 4.33.0 → 4.33.1 (PKSA-fzw3-cjhk-3239 /
  GHSA-84qc-g7hh-cwgg, high severity: the XLSX and ODS readers could be made
  to exhaust memory) and kirschbaum-development/eloquent-power-joins
  4.3.6 → 4.4.1 (PKSA-tkkk-wfhx-zrgy / GHSA-x2qr-f49m-x39g, high severity:
  SQL injection through the operator, aggregation and sort column arguments).

## [1.6.3] - 2026-12-22

### Security

- phpseclib/phpseclib, a dependency with known vulnerabilities, was updated
  3.0.59 → 3.0.60. It fixes one advisory of critical severity
  (PKSA-t1r1-s83d-4yzr: a certificate fetched through the AIA extension was
  added to the trusted authorities), four of high severity
  (PKSA-n28x-2d63-y9w8, PKSA-ymsc-rvsc-2znz, PKSA-wjtf-vg87-7581 and
  PKSA-snpr-wbmx-3qps) and several less severe ones.

## [1.6.2] - 2026-12-18

### Security

- The backend image is built on PHP 8.4.29 instead of 8.4.27. It brings the
  security releases of 2026-11-19 (8.4.28, among others CVE-2026-115560:
  session upload progress leading to unserializing attacker data, and
  CVE-2026-129289: FastCGI request smuggling in PHP-FPM) and of 2026-12-17
  (8.4.29, among others CVE-2026-128988, CVE-2026-150185 and
  CVE-2026-150690).

## [1.6.1] - 2026-12-17

### Security

- Dependencies with known vulnerabilities of high severity were updated:
  symfony/http-foundation, symfony/http-kernel, symfony/mime,
  symfony/serializer and symfony/html-sanitizer 8.1.12 → 8.1.15
  (CVE-2026-149603, CVE-2026-149604, CVE-2026-149605, CVE-2026-149606,
  CVE-2026-149609, CVE-2026-149611, CVE-2026-149613, CVE-2026-149614,
  CVE-2026-149617, CVE-2026-149628, CVE-2026-151725, CVE-2026-151726,
  CVE-2026-151736) and guzzlehttp/guzzle 7.17.5 → 7.19.1 with
  guzzlehttp/psr7 2.13.7 → 2.13.8 (PKSA-m2sm-vwsc-j9wy: a Proxy request
  header was used as the HTTP proxy on CLI application servers).

## [1.6.0] - 2026-12-15

### Added

- The lab upload form finds publications without a PubMed ID, such as
  ChemRxiv preprints, by their DOI. Its search lists publications already
  in MolMeDB from every source, not only those with a PubMed ID, and then
  Europe PMC results, matching PMID, DOI, title or citation, with each
  paper listed once. A DOI that MolMeDB does not know yet is looked up in
  CrossRef and Europe PMC, and the publication is stored on upload (#87).
- The lab upload API takes the publication as `publication_reference` (a
  PMID, a DOI or a DOI link); `publication_pmid` is still accepted. The
  publication lookup returns `reference` and `doi` for each option, and
  `pmid` is empty for publications without one. New uploads keep the
  reference as `publication_reference` (#87).

### Fixed

- An upload, or creating or refreshing a publication in the
  administration, no longer stops with a database error when the
  publication has an author with a single name (such as "Mehr-un-Nisa")
  or an organization or consortium as an author. Such authors are now
  stored, also by `europepmc:validate`, which used to leave them out, and
  citations name them by their full name (#87).
- A DOI holding characters such as `#` or `?` is sent to CrossRef
  encoded, so its publication can be found (#87).
- The sign-in page of the administration offers "Forgot password?" again.
  It opens the password reset of the frontend, which serves the same
  accounts; the administration has no reset of its own (#89).

### Deployment

- One migration runs at start: `authors.first_name` becomes nullable.

## [1.5.2] - 2026-12-10

### Changed

- The notification about a failed background job or scheduled task says
  what failed: the error with a shortened message, when it failed, the
  queue, the attempts, the place in the code and the job UUID for
  `queue:retry`; a scheduled task gives its exit code. A failed upload
  job names the upload, its file, dataset and state, and links it in the
  administration. The stack trace is never sent, and passwords, tokens and
  e-mail addresses in the message are masked (#82).
- When EuropePMC, CrossRef, ChEBI, UniChem, UniProt or RDKit cannot be
  reached, an upload no longer fails with "unknown publication reference"
  or a similar error for data that are valid. It waits and tries again
  every 10 minutes from the row it could not check, at most 12 times at
  the same row, and then stops with a message naming the service that was
  down. A failed lookup is no longer remembered as "not found", and
  structures an interrupted import already stored keep their internal
  identifiers (#84).
- When EuropePMC or CrossRef is down, the publication pages in the
  administration and the lab upload API ask to try again later instead of
  reporting the publication as not found; editing a publication no longer
  clears its identifier and authors. The SMILES check on the predictions
  page and the Turnstile check (registration, password reset, feedback,
  lab upload, predictions) ask to try again later instead of answering
  with a server error. `europepmc:validate` and the import of finished
  predictions stop at the first outage and leave the rest for their next
  run (#84).

### Fixed

- Downloading an export of a publication's interactions no longer fails
  with a server error: its file name starts with the publication's DOI,
  and the slash in it is now replaced by an underscore. The same applies
  to names of other export and prediction files that hold a slash or a
  backslash (#79).

### Security

- spomky-labs/pki-framework 1.6.4, which the web push VAPID signing also
  uses, closes twelve advisories, among them unbounded work on crafted
  certificates (#79).
- web-auth/webauthn-lib 5.3.18 (GHSA-3m9m-888v-4275: x5c sent as a CBOR
  map bypasses attestation chain validation) and spomky-labs/cbor-php
  3.4.3 (GHSA-38w6-mw8w-m6fx: memory exhaustion through nested array
  tags). They come with Fortify's passkey support, which MolMeDB does not
  enable (#79).
- predis/predis 3.7.1 (GHSA-v32q-pmmw-cf38, critical: Redis command
  injection on cluster and replication connections; GHSA-8hxw-46gv-qcm9:
  CPU exhaustion in MONITOR parsing), which MolMeDB uses for its Redis
  caches (#83).
- laravel/framework 13.46.0 (six advisories, among them an open redirect,
  URL injection through X-Forwarded-Prefix and operator injection in the
  short form of `whereRelation()`), nesbot/carbon 3.15.2 (quadratic time
  in `isoFormat()` and `CarbonInterval::fromString()`) and
  guzzlehttp/guzzle 7.17.5 (#83).

## [1.5.1] - 2026-12-06

### Changed

- The scheduled Dependency audit runs every fourth day instead of daily;
  a pull request or push that changes a lock file is still audited at
  once (#73).

### Fixed

- A file upload started on a part of the administration that takes none
  (the sign-in page gives anyone Filament's notifications component) is
  answered as a bad request instead of a server error, and no longer shows
  in the daily system health report as an application error (#69).

### Security

- The frontend's build tools no longer use tar 7.5.23 (high,
  GHSA-25mm-r35j-6hgm and others): Tailwind 4.3.5 needs no tar (#69).
- Laravel 13.45 closes a resource exhaustion through numeric validation of
  an extreme exponent (high, GHSA-c25c-x5r7-2v5m), and web-token/jwt-library
  4.3.1, which signs the web push VAPID token, closes GHSA-47cp-rxmj-fwr5,
  GHSA-9wrh-rc32-f9pr and GHSA-p254-mv9f-8qjr (#73).

## [1.5.0] - 2026-12-01

### Added

- On a phone or a small tablet (below 1024px) the menu is a bar at the
  bottom of the screen, within reach of the thumb: Browse, Search, Lab,
  Stats and More. Browse and More open sheets with the remaining pages;
  More counts the unread notifications (#64).
- When the backend (and so the database) cannot be reached, every page says
  so with a "Try again" button, inside the menu and footer of the site,
  instead of a blank page. A table keeps its search, and a failing backend
  is no longer reported as a missing compound (#64).

### Changed

- The search on a phone is a screen of its own under the bottom bar, with
  the query, the structure drawing and the categories in reach (#64).
- The feedback form opens across the screen of a phone (#64).
- The charts of the statistics fill the width of a phone or a tablet (#64).

### Fixed

- The login card keeps its way home inside it, and its texts are readable
  in both themes (#64).
- The feedback form no longer opens mostly off the screen of a phone when
  the floating buttons are pinned to the right (#64).
- The search and the sheets of a phone no longer flash as they open and
  close (#64).
- The university logo in the footer no longer fills the width of a
  mid-sized screen (#64).
- The chart of interactions no longer runs off a desktop 1280 to 1407px
  wide (#64).
- The logo of the login, registration and password pages no longer fills
  the card of a phone or a mid-sized screen (#68).
- Notifications cleared or marked as read while the backend fails come back
  instead of looking done (#64).
- A deployment no longer waits five minutes for the old RDKit container:
  it runs with an init process, which passes SIGTERM on to the service, so
  it stops at once instead of being killed after the stop timeout.
  The deployment that brings this still waits once: the container it
  replaces was created without the init process (#56).

### Security

- Filament 5.12.3 closes its advisories on the administration: authorization
  of mounted actions, hidden pivot attributes, RichEditor scripts and
  attachments, email verification, login input and export formulas. Its
  stricter validation needed the computed charge and pH range of a
  structure to be numeric fields (#64).
- The build tools no longer use cross-spawn 7.0.6 (critical,
  GHSA-ghv9-86vm-4v8m): the frontend has 7.1.2, and the administration
  assets dropped it with sucrase 3.35.1 (#64).

## [1.4.0] - 2026-11-27

### Added

- The system monitors (`system.monitor`) are notified when the remote
  prediction server stops computing (#51):
  - it does not answer for 10 minutes;
  - its pods cannot start or cannot be created;
  - a component has no ready replica;
  - queued work is not processed for an hour;
  - work runs without a heartbeat.

  A problem is announced after 5 minutes, again when a new kind joins it
  and once a day while it lasts, and its end after two healthy checks.
- The daily system health report has a "Prediction server" check (#51).
- The administration's dashboard shows the prediction server's state,
  problems and components (#51).
- Every notification has its own page with the whole message, as the
  e-mail has it (`/account/notifications/{id}`); a push opens it, a
  signed-out user comes back to it after signing in.
  `/account/notifications` lists the latest 100, and the bell links each
  one (#50).
- This changelog. The Release workflow takes the notes of a release from it
  (#53).

### Changed

- The public `/api/predictions/server-stats` leaves out the cluster and
  per-step activity the prediction server now reports (#51).

### Fixed

- Saving the notification preferences works again (#48).
- After signing in, the user returns to the page they asked for, also from
  the link in a notification e-mail (#48).
- A page opened from an e-mail or a push no longer shows the user signed
  out; the session is renewed while the user is active, "remember me" keeps
  it for 400 days, and a 401 clears a user the backend has signed out (#50).
- A rollout of the prediction server in a namespace at its quota is no
  longer announced as an outage: pods that wait for the quota count only
  while their component is short of replicas and no rollout replaces its
  pods (#53). Telling a rollout apart needs the predictor from
  MolMeDB/MolMem-predictor#2.

### Security

- Login redirect targets can no longer lead off the site
  (`/%09/example.com`, `/.//example.com`) (#48).
- The nginx cache of `/api/structure` and `/api/mol` no longer stores and
  replays `Set-Cookie`, and requests with a remember cookie bypass it (#50).

### Deployment

- Two migrations run at start: the notification template
  `prediction.admin.server_health`, and `configs.value` widened to `text`.
- The full cluster report needs the prediction server from
  MolMeDB/MolMem-predictor#1; with an older one only whether it answers and
  whether its steps move are watched.

## [1.3.0] - 2026-11-26

### Changed

- `canonical_smiles` of structures and prediction structures is RDKit's
  canonical SMILES written in the Kekulé form, which Bingo reads where it
  refused the aromatic form (#49). In the public API most aromatic
  structures get a different value; the fields stay.
- RDKit is pinned to 2026.9.2 (#49).

### Added

- `structures:convert-canonical-smiles` converts the stored records, with a
  dry run, a report of collisions and a rebuild of the Bingo index (#49).

### Fixed

- The remote prediction token is no longer sent to the browser (#46).
- Deleting a category counts assigned records in the trash; rearranging a
  category tree is validated (#46).
- A new structure is computed again by RDKit when it is saved, and refused
  when it is already stored (#46).
- A prediction result stored as a zip archive is unpacked (#46).
- Push notifications are sent without GMP or BCMath, unreadable SMILES are
  skipped in the similarity search, and bcmath is installed in the PHP
  image (#49).

### Security

- Symfony packages are updated to 8.1.12 for the advisories of 2026-11-25.

### Deployment

- No migrations. After deploying, convert the stored SMILES with
  `structures:convert-canonical-smiles` (workers and scheduler stopped,
  dry run first, the reindex at a quiet hour).

## [1.2.0] - 2026-11-24

### Fixed

- RDKit is reached when its address has no scheme; the structure search
  index comparison of the daily report gets 15 minutes (#39).
- A prediction the remote service keeps refusing is failed after five
  refusals (at most 50 a day); a failed prediction without a remote job can
  be requeued (#40).
- The frontend renders pages for the signed-in visitor and no longer signs
  the user out by preloading the logout (#41).
- A prediction whose result is not a COSMO result is given up (#42).
- Uploads of interactions: column mapping, identifiers on a repeated
  import, approval; one transaction at a time writes to the Bingo index of
  structures (#43).
- Administration: category deletion and rearranging, settings, publication
  dates from Europe PMC and CrossRef, the sitemap, method parameters stored
  as jsonb (#44).

### Security

- SQL injection through `sort_by` in the interaction, publication and
  prediction lists is closed; malformed list parameters no longer answer
  with 500 (#43).
- spatie/laravel-permission 8.5, symfony/filesystem 8.1, Node 24.22 in the
  frontend image (#24, #25, #32).

### Deployment

- Three migrations run at start, one of them on the predictions database.

## [1.1.0] - 2026-11-22

### Added

- Errors the application reports are counted, a repeating one is announced
  at once, and a daily system health report goes to `system.monitor` (#19).
- A Dependency audit workflow and weekly Dependabot updates (#22).

### Changed

- A prediction whose result cannot be used is given up after five
  imports (#20).
- Production runs from a deployment directory; the release carries
  `compose.yaml`, `deploy.sh` and `move-to-standalone.sh` (#18). Both
  databases get five minutes to shut down (#21).

### Security

- PHP and npm dependencies updated to versions without known advisories,
  among them Laravel 13.43, Filament 5.12, Livewire 4.4, Symfony 8.1 and
  Next.js 16.4.6 (#22).

## [1.0.0] - 2026-11-21

The first tagged release (#15).

### Added

- Public REST API v1 and the MCP server (`/api/v1`, `/api/v1/mcp`), RDF
  dereferencing, and the nginx that routes every production domain.
- PWA, web push and notification preferences, with batching of frequent
  notifications.
- CI on PostgreSQL with Bingo, frontend checks and build validation of all
  production images; a version tag on `main` publishes the images to GHCR,
  and `deploy.sh` deploys a named version.

### Security

- An audit of the application, with tests for every area: policies of all
  administration resources, upload queue ownership, downloads, prediction
  tokens, push subscriptions, external service clients and roles.

[1.6.6]: https://github.com/MolMeDB/MolMeDB/compare/v1.6.5...v1.6.6
[1.6.5]: https://github.com/MolMeDB/MolMeDB/compare/v1.6.4...v1.6.5
[1.6.4]: https://github.com/MolMeDB/MolMeDB/compare/v1.6.3...v1.6.4
[1.6.3]: https://github.com/MolMeDB/MolMeDB/compare/v1.6.2...v1.6.3
[1.6.2]: https://github.com/MolMeDB/MolMeDB/compare/v1.6.1...v1.6.2
[1.6.1]: https://github.com/MolMeDB/MolMeDB/compare/v1.6.0...v1.6.1
[1.6.0]: https://github.com/MolMeDB/MolMeDB/compare/v1.5.2...v1.6.0
[1.5.2]: https://github.com/MolMeDB/MolMeDB/compare/v1.5.1...v1.5.2
[1.5.1]: https://github.com/MolMeDB/MolMeDB/compare/v1.5.0...v1.5.1
[1.5.0]: https://github.com/MolMeDB/MolMeDB/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/MolMeDB/MolMeDB/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/MolMeDB/MolMeDB/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/MolMeDB/MolMeDB/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/MolMeDB/MolMeDB/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/MolMeDB/MolMeDB/releases/tag/v1.0.0
