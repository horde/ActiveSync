# ActiveSync TODO

Last reviewed: 2026-12-14

This file tracks **remaining** work. For what the library already supports,
see the doc index in the package `README.md` — in particular
[`protocol-versions.md`](protocol-versions.md) (versions, commands, per-version
behaviour) and [`configuration.md`](configuration.md) (deployment setup).

Items are grouped by release target. The release model (agreed with the
co-maintainer in the review of
[#124](https://github.com/horde/ActiveSync/pull/124), 2026-12) is:

- **Horde 6.1 / FRAMEWORK_6_1 (3.4.x)** — the line currently being released.
  Only additive, backward-compatible work lands here.
- **Horde 6.2 / FRAMEWORK_6_2** — the new `src/` API is **added** next to
  the old one, the old API is **deprecated** and **feature-frozen**, and a
  **feature switch** selects which stack serves a request. Nothing is
  removed. `src/` classes that are still moving are annotated
  `@experimental` (technology preview), which permits changes to that part
  of the code inside an otherwise stable release.
- **Horde 7 / FRAMEWORK_7_0** — the old `lib/` API and the feature switch
  are **removed**. No breaking change happens before this line; it should
  follow soon after 6.2.
- **Deferred** — no release target.

Status as of this review: `FRAMEWORK_6_1` was opened at 3.4.0-alpha and
differs from `FRAMEWORK_6_0` only in CI/tooling (PHP 8.1 support dropped,
php-cs-fixer, dynamic-property fixes) plus the bugfixes that are backported
to both lines. None of the 6.2 roadmap below has been started; `src/` holds
only the `Ops` health model and the `Calendar` time resolver, both of which
are released, stable API (not `@experimental`).

## Horde 6.1 / FRAMEWORK_6_1 (3.4.x) — additive only

Rule for this section: nothing here may change wire behaviour, persisted
state, or the public API in a way that breaks a FRAMEWORK_6_0 backend. The
structural refactor is a 6.2 item; a half-built parallel stack must not ship
in a minor.

### Done for 3.4.0

- **Deprecation annotations** (`@deprecated since 3.4.0`) on the API surface
  that gets a `src/` replacement in 6.2 and is removed in 7.0, so backend
  authors get notice two releases ahead:
  - `Horde_Controller_Request_Http` as constructor parameter, `$request`
    property, and `__get('request')` on `Horde_ActiveSync` → `horde/http`
    (PSR-7) request object.
  - Static `Horde_ActiveSync::$_logger`, `$_version`, `$_device` →
    per-request values / injected logger.
  - `Horde_ActiveSync::_wrapLogger()` and the `Horde_Log_Logger` return type
    of `Horde_ActiveSync_Interface_LoggerFactory::create()` → PSR-3
    `Psr\Log\LoggerInterface`.
  - `Horde_ActiveSync_State_Base::listDevices()` returning storage field
    hashes → `Horde_ActiveSync_Device` objects.
  - SMS phantom ids (`IGNORESMS_*`) in
    `Horde_ActiveSync_Connector_Importer::importMessageChange()` → backend
    opt-in.
  - Class-level notice on `Horde_ActiveSync` that the WBXML tag constants
    follow legacy Z-Push naming and will move to MS-AS*-named codepage
    classes.
- **`Horde_ActiveSync_Exception_Protocol`** as the common parent for
  protocol-level failures (`Horde_ActiveSync_Exception_InvalidRequest` is the
  first subtype). Additive: every protocol exception is still a
  `Horde_ActiveSync_Exception`, so existing catch blocks are unaffected.
  Named after the existing `Horde_ActiveSync_Exception_*` convention rather
  than the `Horde_ActiveSync_Protocol_Exception` spelling used in earlier
  revisions of this file. Further tightening of the hierarchy (moving
  WBXML decode errors and unsupported-command paths onto the new type) is
  part of the 6.2 *Protocol and class layout* work.

### Open for 3.4.x (only if a concrete need appears)

- Accept a `horde/http` `ServerRequest` *alongside* `Horde_Controller_Request_Http`
  through a thin adapter, so `horde/rpc` can move first. `horde/controller`
  is already only a **dev** dependency of this library; the runtime type is
  supplied by `horde/rpc`.
- SMS passthrough with backend opt-in (default stays "ignore"; four call
  sites in `Connector_Importer`). No known client demand.

## Deferred (low priority or no known client)

- **ItemOperations `Schema` requests**

  The decoder skips `ItemOperations:Schema` subtrees without acting on them.
  No client in active use is known to require schema-based fetches. Revisit if
  a device surfaces a concrete failure.

- **HTTP 503 throttling (`X-MS-Throttle`)**

  Exchange-style overload signalling is not implemented. Only relevant at high
  load or when deliberately rate-limiting devices.

  See [Microsoft throttling guidance](https://learn.microsoft.com/en-us/previous-versions/office/developer/exchange-server-interoperability-guidance/jj899829(v=exchg.140)).

- **Task `Regenerate=1` (Outlook regenerating tasks)**

  Not supported — Nag uses fixed RRULE + `completions[]`, not post-completion
  regenerated due dates. Phase 0 (2026-06-23) saw `Regenerate=0` only on
  Outlook weekly-series traffic. Documented in `doc/protocol-versions.md`
  (Tasks section).

- **Opaque (random) UIDs for new foldermap entries**

  Deterministic UID derivation (#81) remains the generator; the persistent
  `foldermap` (#87) makes it a safety net only. Switching new entries to
  opaque UIDs has no user-visible gain and touches persisted state, so it
  waits for the 6.2 storage refactor if it happens at all.

## Operations and monitoring (implemented across packages)

The shared, storage-independent health evaluator and DTOs live in this
library. The fleet snapshot service lives in `horde/core`; the
`horde-activesync` CLI and ActiveSync Administration page live in
`horde/horde` (the `horde/base` repository). See
[`ops-monitor.md`](ops-monitor.md) for the health model and operator cookbook.
Epic [#99](https://github.com/horde/ActiveSync/issues/99) tracked this and
can be closed.

## Horde 6.2 / FRAMEWORK_6_2 (new `src/` API next to the frozen `lib/` API)

Do not start these ad hoc on FRAMEWORK_6_0 or FRAMEWORK_6_1. Each item
touches public API surface, persisted state, or both. Target: the
`FRAMEWORK_6_2` branch once it opens.

6.2 is **not** a breaking release. The items below describe the new `src/`
stack; the old `lib/` stack stays in place, unchanged in behaviour, and
keeps serving requests until a deployment flips the feature switch. The
removal of `lib/` is a separate, later step (see *Horde 7* below). Where an
entry says "rename", "replace", or "eliminate", read it as "the `src/`
design does this differently from `lib/`" — not as an edit to `lib/`.

### Approach and instructions (agreed 2026-07, refined 2026-12)

Co-maintainer agreement for the larger reworks:

1. **Branch:** land this work on `FRAMEWORK_6_2`, not on a release line
   that is already in alpha/stable.
2. **Build in `src/` first:** establish the clean PSR-4 architecture under
   `src/` (`Horde\ActiveSync\...`) as the primary implementation.
3. **Leave `lib/` alone — feature-freeze it:** do not rewrite or migrate the
   legacy `Horde_ActiveSync_*` classmap tree in lockstep. Keep `lib/` stable
   so FRAMEWORK_6_0 / FRAMEWORK_6_1 consumers and the interim path stay
   untouched. From 6.2 on, `lib/` receives bugfixes only; new behaviour goes
   into `src/`.
4. **Feature switch:** when the `src/` stack is ready, introduce it behind a
   toggle (config / feature flag) so deployments can switch between the
   legacy `lib/` path and the new `src/` path. Make the cutover reversible
   until the new stack is proven. Default stays legacy for all of 6.2.
5. **`@experimental` for the preview:** annotate `src/` classes that are
   still moving with `@experimental` in the class docblock. That marks them
   as technology preview inside a stable release: their signatures may
   change between 6.2.x releases without a deprecation cycle. Remove the
   annotation when a class is final enough to be covered by the normal BC
   promise. `src/` classes that already shipped as stable API (`Ops`,
   `Calendar`) are not `@experimental` and follow the normal rules.
6. **Deprecate, do not remove:** everything in `lib/` that the `src/` stack
   supersedes carries `@deprecated` (the 3.4.0 annotations are the first
   batch; extend them as the `src/` surface grows). Removal is 7.0 work.

Practical rules while implementing:

- Prefer new classes, interfaces, and traits under `src/`; add tests against
  those types.
- Do not bulk-move or rename existing `lib/` classes as part of iterative
  development.
- Wire Core / driver / RPC integration so the feature switch selects which
  stack handles a request — avoid dual-maintenance of the same logic in
  both trees where possible (share via traits or thin adapters only when
  needed).
- Document the flag name and default (legacy until explicitly enabled) when
  the switch lands.
- The `@deprecated since 3.4.0` annotations listed under *Horde 6.1* mark
  the surface that `src/` supersedes; keep them in sync when the scope
  changes, and point each one at its `src/` replacement once that exists.

## Horde 7 / FRAMEWORK_7_0 (removal of the old API)

The first line that may break backends. Planned content:

- Remove the `lib/` stack and the feature switch; `src/` is the only
  implementation.
- Remove everything annotated `@deprecated` in 3.4.0 and later.
- Drop the `@experimental` annotations that are still present; what ships
  in 7.0 is the stable API.
- Drop `horde/controller` from the dependency list.

Should follow soon after 6.2 so the two stacks do not have to be maintained
side by side for long.

### Architectural direction (review note, 2026-06-24)

Larger refactor work should land together with these baseline changes rather
than as isolated class extractions — still under the Approach above (`src/`
first, `lib/` untouched, feature-switch cutover):

- Replace `horde/controller` (`Horde_Controller_Request_Http`) with
  `horde/http` request and response objects. The `horde/http` package on
  FRAMEWORK_6_1 already provides `ServerRequest` / `Response`.
- PSR-4 class names throughout (`Horde\ActiveSync\...`) instead of
  underscore-separated `Horde_ActiveSync_*`.
- PSR-3 logging via `Horde\Log\Logger` instead of `Horde_Log_Logger`
  (available on FRAMEWORK_6_1).
- Move from inheritance-based extension (subclass `Driver_Base`,
  `Connector`, etc.) to pluggable subsystem implementations behind
  interfaces, so backends compose collaborators instead of overriding
  protected methods.

The existing entries below predate this framing and should be folded into it
when work proceeds:

- Horde\ActiveSync owns the backend/repository interfaces and null implementations.
- On a case-by-case basis, Horde\ActiveSync also owns default implementations as makes sense. These are marked final and reusable code is exposed as traits.
- SQL, Mongo or other backends are owned by Horde\Core
- Library owns a generic AuthBackendInterface, Core owns an implementation which ties into Horde Auth.
- Certificate validation becomes a validator interface owned by
  Horde\ActiveSync; Core owns the implementation and its configuration.
  Today `Request_ValidateCert` performs the OpenSSL purpose/trust checks
  (and the CRL/chain TODOs) inline in the request handler, which is the
  wrong layer for that concern (review note on
  [horde/ActiveSync#74](https://github.com/horde/ActiveSync/pull/74),
  2026-07-02).
- Interaction with orthogonal subsystems happens via PSR Events.

### Protocol and class layout

- Consolidate non-protocol constants into a dedicated class.
- Rename WBXML tag constants to match MS-AS* document names (today many follow
  legacy Z-Push naming; deprecation notice on `Horde_ActiveSync` since 3.4.0).
- Decouple WBXML codepage tables from `Horde_ActiveSync_Wbxml_Encoder` /
  `Decoder` into separate classes.
- Add field-definition metadata (e.g. maximum encoded size) on message maps.
- Tighten the exception hierarchy on top of
  `Horde_ActiveSync_Exception_Protocol` (3.4.0): route WBXML decode errors,
  unsupported commands, and MS-ASCMD violations through protocol subtypes;
  keep storage/backend failures outside it.

### Request / response pipeline

- Split request parsing from handling (`Request_Parser` +
  `Request_Handler`); stream large inbound bodies instead of buffering.
- Replace `Horde_Controller_Request_Http` with a `horde/http` request
  object; add a matching response object and move header logic out of
  `Horde_Rpc_ActiveSync`. Sync-only chunked streaming in
  `Horde_Rpc_ActiveSync` ([#83](https://github.com/horde/ActiveSync/issues/83))
  and streamed Search ([#105](https://github.com/horde/ActiveSync/pull/105))
  are the shipped interim; the response object generalises them.
- Move non-server helpers out of `Horde_ActiveSync` (truncation helpers,
  version negotiation utilities, etc.).
- Leverage horde/version

### State, storage, and identity

- Rename `Horde_ActiveSync_State_*` to `Horde_ActiveSync_Storage_*` (or
  extract a storage layer) — these classes already manage more than sync keys.
- Return `Horde_ActiveSync_Device` objects from `listDevices()` instead
  of SQL field hashes; accept device property names in filters
  (deprecation notice since 3.4.0).
- Eliminate static `Horde_ActiveSync::$_*` properties (logger, device,
  version) (deprecation notice since 3.4.0).
- Unify `serverid` vs backend folder names: one map, server IDs everywhere
  inside the library; backend IDs only at the driver boundary.
- Fold `SyncCache` and per-collection state into the device object where
  practical.
- Implement `Horde_ActiveSync_SyncKey` as a first-class type. The owner
  check added in [#116](https://github.com/horde/ActiveSync/pull/116) /
  [#118](https://github.com/horde/ActiveSync/pull/118) (state rows are
  bound to device id, user, and folder) belongs on that type.
- Replace the PHP `serialize()` blobs in `sync_data` / `cache_data` with a
  versioned, cheaper serialization format (deferred from
  [#88](https://github.com/horde/ActiveSync/issues/88); see
  [`sync-performance.md`](sync-performance.md) *Deferred work*).
- Dedicated columns (or tables) for hot SyncCache fields (`timestamp`,
  `lasthbsyncstarted`, per-collection synckeys) so partial reads and
  compare-and-swap writes replace blob merges — supersedes the dirty-field
  merge from #88 and the "Stronger SyncCache CAS / partial-field save"
  follow-up under *Folder UID map* below. Requires a migration, which is why
  it cannot land in a minor.

### Driver and backend shape

- Repository (or similar) per collection class instead of monolithic
  `Horde_ActiveSync_Driver_Base` / `Horde_Core_ActiveSync_Connector`
  switch statements.
- Normalize folder create/edit/delete to accept and return
  `Horde_ActiveSync_Message_Folder` objects consistently. Multiplexed
  non-email folders (`Calendar:ID`, `Tasks:ID`, …) already work, but
  method signatures and return shapes still vary.
- Store `Horde_ActiveSync::CLASS_*` and `FOLDER_TYPE_*` in persisted state
  to stop converting between them at runtime.
- Consolidate folder UID ↔ backend ID mapping (today split across
  `Horde_ActiveSync_Collections` and the driver).
- **Folder UID map vs volatile folder cache**

  **Done (3.x):** Persistent SyncCache `foldermap` (`backend_serverid` →
  `eas_folder_uid`) survives `clearFolders()`. FolderSync `synckey=0` no longer
  clears+saves an empty folders map mid-rebuild (Sql/Mongo `_resetDeviceState`);
  the live hierarchy is reconciled via `reconcileFolders()` after export.
  Collection synckeys are kept across that reset as well
  ([#121](https://github.com/horde/ActiveSync/pull/121)), so explicit PING
  requests keep monitoring the folders; `reconcileFolders()` drops the
  collections of folders that are gone. Collections with a synckey but no
  `folders[]` cache row are healed from the foldermap or dropped as ghosts
  ([#106](https://github.com/horde/ActiveSync/pull/106)).
  `getFolderUidToBackendIdMap()` prefers `foldermap`; Collections resolve UIDs
  via foldermap fallback when the folders cache entry is missing. Renames update
  foldermap in place; deletes prune map entries.

  **Remaining for 6.2:**

  1. Stronger SyncCache CAS / partial-field save to reduce last-write-wins under
     concurrent non-FolderSync writers (merges into *Dedicated columns* above).
  2. Fold into the storage refactor — overlaps "Unify serverid vs backend
     folder names" and "Fold SyncCache into device object".

  Opaque UIDs for new map entries are listed under *Deferred*.

  **Key code paths:** `SyncCache.php` (`foldermap`, `reconcileFolders`,
  `ensureFolderMap`, `healCollectionsMissingFolderCache`),
  `State/{Base,Sql,Mongo}.php` (`getFolderUidToBackendIdMap`,
  `_resetDeviceState`), `Collections.php`, `Request/FolderSync.php`.

- Pass `FILTERTYPE_*` to the driver by constant, not precomputed cutoff
  timestamps (supersedes the near-term `INCOMPLETETASKS` fix style).
- Split `getMessage()` into per-class methods with shared base logic.
- Merge the per-message envelope/structure and body FETCHes in
  `Imap_EasMessageBuilder` / `Imap_MessageBodyData` into one IMAP command
  per export batch (deferred from
  [#88](https://github.com/horde/ActiveSync/issues/88) — high risk in the
  message-building hot path for modest gain).
- `Horde_ActiveSync_Change_Filter` (or equivalent) for client-specific
  workarounds. `Horde_ActiveSync_Device::hasQuirk()`
  ([#89](https://github.com/horde/ActiveSync/pull/89)) centralises the
  *detection* of client quirks; a filter framework would centralise the
  *application* of per-client change rewrites, which today still live at the
  individual call sites (MOVEITEMS duplicates, draft aliasing, ...).
- Move mail send/forward/reply helpers from `Horde_Core_ActiveSync_Mail` into
  the activesync package behind injectable mailer/identity dependencies.
- **SMS:** today SMS is deliberately stubbed — imports return `IGNORESMS_*`
  phantom UIDs so broken clients do not break email sync (deprecation notice
  since 3.4.0). Pass SMS collections to the backend and let it opt in/out
  instead of hard-coding ignores in `Horde_ActiveSync_Connector_Importer`.
- **Backend error classification via SPL exceptions.** Today a backend
  signals "client data rejected, do not retry" (Sync `Status 6`) by throwing
  an exception that implements the marker interface
  `Horde\Exception\InvalidDataThrowable`
  ([horde/Exception#6](https://github.com/horde/Exception/pull/6),
  [horde/Core#248](https://github.com/horde/Core/pull/248),
  [#111](https://github.com/horde/ActiveSync/pull/111)). The marker exists
  only because the legacy `<App>_Exception` classes are fixed to
  `Horde_Exception_Wrapped` and cannot also extend an SPL type. When the
  app exceptions move to `src/` (PSR-4), base them on the SPL hierarchy —
  `HordeUnexpectedValueException` for "value does not fit the constraints"
  (`Turba_Exception_InvalidAttribute` first) — keep `implements
  InvalidDataThrowable` for the retry-policy contract, and let the `src/`
  driver classify on `UnexpectedValueException` / `InvalidArgumentException`
  as well (review note by ralflang on horde/Exception#6). This is
  cross-package work (Turba, Nag, Kronolith exceptions first) and therefore
  cannot be an ActiveSync-only item. Do not widen the `lib/`
  `Horde_Core_ActiveSync_Driver::_importFailure()` check on 6.0/6.1: a DB
  result that fails an enum check is also an `UnexpectedValueException` but
  a server problem (`Status 5`).

### Sync data structures

- `Horde_ActiveSync_Sync_Options` (and similar) for collection options /
  body preferences instead of raw arrays.
- Collection object replacing the associative collection array in `Sync.php`.
  The array carries ~34 keys across ~440 read sites (`Request/Sync.php` 181,
  `SyncCache.php` 138, `Collections.php` 63) and mixes four concerns:
  identity (`id`, `class`, `serverid`, `type`), persisted sync state
  (`synckey`, `newsynckey`, `lastsynckey`, `getchanges`, `pingable`,
  `backlog`, `backlogpings`), client-negotiated options (`windowsize`,
  `filtertype`, `truncation`, `mimesupport`, `bodyprefs`, `conflict`,
  `deletesasmoves`, `conversationmode`, …), and per-request scratch
  (`clientids`, `fetchids`, `removes`, `modifiedids`, `importedchanges`,
  `importfailures`, `atchash`, `instanceid_removes`, …). Target shape:
  - `SyncCollection` for identity plus persisted sync state, with
    `Horde_ActiveSync_SyncKey` as a first-class type (see *State, storage,
    and identity* above); `Sync_Options` for the negotiated options; the
    Changes object below for per-request scratch. Do not fold all four into
    one interface.
  - Storage stays an array. `SyncCache` hydrates rows into objects on load
    and dehydrates on save; never `serialize()` the objects into
    `cache_data`, which would change the blob format.
  - `ArrayAccess` on the concrete `SyncCollection` class is a migration
    shim so `$collection['class']` keeps working in `Sync.php`, ideally
    logging deprecated access. Remove it once `Sync.php` is converted. Keep
    it off the interface so the array API does not become permanent.
  - Order: `SyncCache::addCollection()` first (it defines the persisted
    fields), then `Collections.php`, then `Sync.php` (hot protocol path,
    largest, riskiest).
  - `Horde\ActiveSync\Ops\CollectionFacts` (health monitor, #100) is a
    seven-field read-only projection built in
    `DeviceHealthFactory::collectionFacts()`, the only place that converts
    cache rows. Once `SyncCollection` exists, build the projection from it
    or let `HealthEvaluator` consume `SyncCollection` directly; then drop
    `CollectionFacts`. It is not the domain object and must not grow into
    one.
- Changes object (array, `SplFixedArray`, or temp stream) to cap memory on
  large initial mailbox syncs and to unify the `add` / `modify` / `delete`
  shapes between email and PIM collections. Streaming v1 ([#83](https://github.com/horde/ActiveSync/issues/83))
  uses count-based `maxmessagesperresponse` and per-message flush instead; a
  proper Changes object follows here.
- Sync-reply objects per collection type; move logic out of
  `Horde_ActiveSync_Connector_Exporter_Sync`.
- Configuration builder for server/driver construction (Ping-related settings
  are no longer Ping-only).
- **Unify batch-size vectors:** `maximumwindowsize` (client WindowSize
  override, ping settings) and `maxmessagesperresponse` (streaming batch
  cap, #83) both feed the same export-loop bound via `min()`. They stay
  separate on 3.x for rollback semantics (streaming cap must not leak into
  buffered mode), but the Sync options / configuration-builder refactor
  should collapse them into one batching policy.

### Miscellaneous

- Single logger access point instead of injecting `Horde_Log_Logger`
  everywhere — resolved by PSR-3 constructor injection in the `src/` stack;
  `_wrapLogger()` and `Horde_ActiveSync_Log_Logger_Deprecated` go away.
- `Horde_ActiveSync_Message_Date` (or shared date helper) for POOM date
  normalisation currently scattered in message classes.
- Device class hierarchy instead of one `Horde_ActiveSync_Device` with all
  properties.

## Recently completed

Verified in the 3.x tree (FRAMEWORK_6_0 and FRAMEWORK_6_1). Removed from
the active backlog; kept here so this file does not resurrect settled work.

### Since 2026-07 (3.1–3.3)

- **Device-change state isolation** ([#116](https://github.com/horde/ActiveSync/pull/116),
  [#118](https://github.com/horde/ActiveSync/pull/118), fixes #115): sync
  state rows are bound to device id, user, and folder; a device presenting a
  foreign key series gets `StateGone` and its own series. `State_Sql`
  recovers from a failed `INSERT` on PostgreSQL; Mongo keeps the lock on the
  document it was taken on.
- **Keep collection synckeys across FolderSync `synckey=0`**
  ([#121](https://github.com/horde/ActiveSync/pull/121) / 6.0 backport
  [#122](https://github.com/horde/ActiveSync/pull/122)).
- **Ghost collection healing** ([#106](https://github.com/horde/ActiveSync/pull/106)):
  collections with a synckey but no `folders[]` row are restored from the
  foldermap or dropped, instead of PING answering Status 7 forever.
- **Ghost item eviction via deferred synthetic deletions**
  ([#90](https://github.com/horde/ActiveSync/pull/90)).
- **PING stall fixes** ([#103](https://github.com/horde/ActiveSync/pull/103),
  fixes #102): no empty HTTP 200 on `COLLECTION_ERR_STALE`; per-collection
  backlog flag resumes abandoned windowed SYNC drains.
- **Per-item status for failed imports** ([#111](https://github.com/horde/ActiveSync/pull/111),
  with [horde/Exception#6](https://github.com/horde/Exception/pull/6) and
  [horde/Core#248](https://github.com/horde/Core/pull/248)): backends throw
  `Horde\Exception\InvalidDataThrowable` to get Sync `Status 6` instead of
  `Status 5`.
- **`State_Sql` holds no DB transaction across backend calls**
  ([#110](https://github.com/horde/ActiveSync/pull/110), fixes #109).
- **Streamed mailbox Search** ([#105](https://github.com/horde/ActiveSync/pull/105))
  so Gmail Android's 30 s read timeout no longer kills Search.
- **Meeting requests read with the `Horde\Icalendar` reader**
  ([#113](https://github.com/horde/ActiveSync/pull/113)).
- **Forced Sync `TruncationSize` override** ([#96](https://github.com/horde/ActiveSync/pull/96))
  and bogus `BINARY.SIZE` handling ([#98](https://github.com/horde/ActiveSync/pull/98)).
- **Recurring-series `InstanceId` removes** applied in full
  ([#97](https://github.com/horde/ActiveSync/pull/97)); draft no-op rewrites
  skipped and `\Deleted` treated as removed ([#95](https://github.com/horde/ActiveSync/pull/95));
  draft changes exported under the client's ServerId ([#93](https://github.com/horde/ActiveSync/pull/93)).
- **Client quirks centralised** in `Horde_ActiveSync_Device::hasQuirk()`
  ([#89](https://github.com/horde/ActiveSync/pull/89)).
- **Operations monitor** ([#107](https://github.com/horde/ActiveSync/pull/107),
  [#108](https://github.com/horde/ActiveSync/pull/108), epic #99):
  `Horde\ActiveSync\Ops` health evaluator and DTOs; fleet snapshot in
  `horde/core`; CLI and admin page in `horde/horde`.
- **`src/` autoload declared in `.horde.yml`** ([#119](https://github.com/horde/ActiveSync/pull/119)).

### Protocol versions and commands

- EAS **16.0** and **16.1** as supported ceilings (`VERSION_SIXTEEN`,
  `VERSION_SIXTEENONE`).
- EAS 16.0 **Find** command with mailbox/GAL search
  (`Horde_ActiveSync_Request_Find`).
- **Find KQL parser** (`Horde_ActiveSync_Find_Kql`) — boolean operators,
  parentheses, implicit `AND`, and common Outlook property restrictions
  (`from`/`to`/`cc`/`bcc`/`subject`/`body`/`participants`,
  `category`, `hasattachment`, `isread`/`isflagged`, `importance`,
  `received`/`sent` dates, `size`) mapped to IMAP search. Full Exchange
  KQL (`NEAR`/proximity, wildcards, folder/conversation scoping, uncommon
  MS-ASCMD properties) is out of scope for the IMAP-backed implementation.
- **Autodiscover**, **ItemOperations** (fetch/move/empty; not Schema),
  **Settings**, **Provision**, **Ping**, **Search**, **ValidateCert** — all
  present for supported versions (see `doc/protocol-versions.md`).

### EAS 16.0 calendar (library + `horde/kronolith` + `horde/core`)

- Instance model: bound exceptions as top-level items with `InstanceId`;
  modified instances omitted from master `Exceptions` at 16.0+.
- `ClientUid` import/export round-trip.
- `AirSyncBase:Location` import/export (display name + coordinates).
- Inbound appointment validation strips forbidden fields instead of rejecting.
- Initial calendar sync hides bound exceptions only for protocol versions
  below 16.0.

### EAS 16.0 mail (`horde/core`)

- Draft folder content changes use `CHANGE_TYPE_DRAFT`.
- Draft send via `POOMMAIL2:Send` (`toRfc822Stream()` + SMTP).
- `Forwardee` objects on SmartForward/SmartReply.

### EAS 16.1 (library + `horde/core` + `horde/kronolith` + `horde/itip` + `horde/imp`)

- `MeetingResponse` `ProposedStartTime` / `ProposedEndTime` with RFC5546
  `METHOD=COUNTER` / `DECLINECOUNTER`.
- Attendee proposed times stored and exported on calendar sync.
- `DisallowNewTimeProposal` export from Kronolith (iCal `DISALLOW-COUNTER`).
- `Provision:AccountOnlyRemoteWipe` with admin and prefs UI.

### Calendar invitations (iTIP mail + ActiveSync) (`horde/activesync` +
`horde/kronolith` + `horde/itip` + `horde/imp`)

- Recurring meeting requests in mail: `MeetingRequest` exports
  `instancetype` and `MeetingRequestRecurrence` from embedded iCal RRULE /
  `RECURRENCE-ID` data.
- Outbound invitation MIME simplified to `multipart/alternative` (plain,
  HTML, inline `text/calendar`) via `Horde\Itip\Generator\MimeEnvelopeBuilder`.
- IMP shows iTip RSVP UI above the HTML notification body for invitation mail.

### Multi-folder PIM

- Multiplexed calendar, contact, task, and note folders
  (`Class:backendId` server IDs, device `multiplex` flag).

### Task recurrence (`horde/nag` + ActiveSync)

- Single-instance completion: `DEADOCUR` / `Complete` / master due advance →
  Nag `completions[]` (`fromASTask` / `import` merge).
- Export: next due via `getNextDue()`; `seriesIsFullyComplete()` for
  `complete` flag.
- PING `StateGone` recovery for stale collection synckeys during long poll.
- **Not supported:** `POOMTASKS:Regenerate=1` (documented limitation).

### Sync response streaming ([#83](https://github.com/horde/ActiveSync/issues/83), 2026-07-24)

- Incremental Sync WBXML delivery (chunked HTTP for `Cmd=Sync` only) so
  clients with ~30s read timeouts (Gmail Android) receive body bytes while
  work continues — export flush per message and deferred import of
  client-sent commands with WBXML keep-alive tokens
  (`Encoder::keepAlive()`).
- Companion changes in `horde/rpc` (`Horde_Rpc_ActiveSync` streaming path)
  and `horde/horde` (`rpc.php` config passthrough, `conf.xml` keys).
- Config: `streaming` defaults to `true`; rollback via `streaming = false`
  (restores buffered `Content-Length` + legacy `maxresponsetime`).
- Validated: author iOS soak; reporter export-path + up-sync (Gmail
  Android) confirmation. Design and operator notes:
  [`sync-streaming.md`](sync-streaming.md). Motivated by
  [#77](https://github.com/horde/ActiveSync/issues/77).
- Partial step toward the 6.2 "Request / response pipeline" and
  "Changes object" work — not a substitute for that refactor.

### Email sync and polling performance ([#88](https://github.com/horde/ActiveSync/issues/88), 2026-07-24)

- One batched IMAP `STATUS` (LIST-STATUS) round trip per PING/heartbeat
  poll iteration instead of one per folder.
- Lock-free, memoized read-only state loads on the polling path: no
  collection lock, no GC, no `SELECT … FOR UPDATE`; zero SQL on unchanged
  synckeys.
- Dirty-field SyncCache saves on SQL (merge instead of blob overwrite,
  skip when clean).
- Batched email fetches in `Connector_Exporter_Sync` via the optional
  `Driver_Base::getMessagesBulk()`; driver implementation in `horde/core`.
- All optimizations are hints with explicit per-item fallbacks;
  foreign-client change detection is unchanged. Design, invariants, and
  observability: [`sync-performance.md`](sync-performance.md).

### Stability (3.0.0-RC1 and related)

- Deterministic EAS folder UIDs on cache rebuild (#81, 2026-07-09).
- Persistent SyncCache `foldermap` + FolderSync reconcile (#87; see
  "Folder UID map vs volatile folder cache").
- Idempotent email import so retries do not duplicate IMAP messages
  ([#86](https://github.com/horde/ActiveSync/pull/86), fixes #85).
- `FILTERTYPE_INCOMPLETETASKS`: pass FilterType to the driver; incomplete-only
  task sync in `horde/core` / `horde/nag`; no longer encode filter `8` as a
  Unix cutoff (avoids mail/calendar misconfiguration).
- `FOLDERSYNC_REQUIRED` loop guard: per-device counter in sync cache stops
  returning status `12` (SYNC) / `7` (PING) after five ignored responses;
  escalates to KEYMISMATCH / server error so broken clients can recover.
- SQL/Mongo row locks for parallel state access.
- Reject and repair corrupt `sync_data` on load/save.
- Separate PING watermark from SYNC modseq (iOS mail loop fix).
- Hardened initial-sync ACK and KEYMISMATCH on corrupt state.
- Meeting invitation RSVP / `MeetingResponse` improvements.
- Hardening round 2026-07-10 (#71, #73, #74, #76, #78, #79, #80, #82):
  Autodiscover v2 JSON, base64 URI decoding, auth header parsing, XML
  escaping, ValidateCert, invalid timezone blobs, null IMAP client /
  charset guards, empty OOF messages.

### Older but still relevant

- EAS 16 draft **sync** (create/edit drafts on device) since 2.36.0.
- MOVEITEMS duplicate-message fix.
- Multiple SYNC/PING/OPTIONS loop fixes for broken clients (see
  `doc/changelog.yml`).
