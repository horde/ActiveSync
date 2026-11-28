# ActiveSync TODO

Last reviewed: 2026-07-24

This file tracks **remaining** work. For what the library already supports,
see the doc index in the package `README.md` — in particular
[`protocol-versions.md`](protocol-versions.md) (versions, commands, per-version
behaviour) and [`configuration.md`](configuration.md) (deployment setup).

Items are grouped by intent. The **Horde 6 / FRAMEWORK_6_1** section is a
breaking-change roadmap — do not implement those entries on the
FRAMEWORK_6_0 / 3.x line.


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

## Operations and monitoring (implemented across packages)

The shared, storage-independent health evaluator and DTOs live in this
library. The fleet snapshot service lives in `horde/core`; the
`horde-activesync` CLI and ActiveSync Administration page live in
`horde/horde` (the `horde/base` repository). See
[`ops-monitor.md`](ops-monitor.md) for the health model and operator cookbook.

## Horde 6 / FRAMEWORK_6_1 (breaking changes — planned refactor)

Do not start these ad hoc on FRAMEWORK_6_0. Each item touches public API
surface, persisted state, or both. Target branch: **FRAMEWORK_6_1**.

### Approach and instructions (agreed 2026-07)

Co-maintainer agreement for the larger reworks:

1. **Branch:** land this work on **FRAMEWORK_6_1**, not FRAMEWORK_6_0.
2. **Build in `src/` first:** establish the clean PSR-4 architecture under
   `src/` (`Horde\ActiveSync\...`) as the primary implementation.
3. **Leave `lib/` alone:** do not rewrite or migrate the legacy
   `Horde_ActiveSync_*` classmap tree in lockstep. Keep `lib/` stable so
   FRAMEWORK_6_0 / 3.x consumers and the interim path stay untouched.
4. **Feature switch:** when the `src/` stack is ready, introduce it behind a
   toggle (config / feature flag) so deployments can switch between the
   legacy `lib/` path and the new `src/` path. Make the cutover reversible
   until the new stack is proven.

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

### Architectural direction (review note, 2026-06-24)

Larger refactor work should land together with these baseline changes rather
than as isolated class extractions — still under the Approach above (`src/`
first, `lib/` untouched, feature-switch cutover on FRAMEWORK_6_1):

- Replace `horde/controller` (`Horde_Controller_Request_Http`) with
  `horde/http` request and response objects.
- PSR-4 class names throughout (`Horde\ActiveSync\...`) instead of
  underscore-separated `Horde_ActiveSync_*`.
- PSR-3 logging via `Horde\Log\Logger` instead of `Horde_Log_Logger`.
- Move from inheritance-based extension (subclass `Driver_Base`,
  `Connector`, etc.) to pluggable subsystem implementations behind
  interfaces, so backends compose collaborators instead of overriding
  protected methods.

The existing entries below predate this framing and should be folded into it
when work proceeds on FRAMEWORK_6_1.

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
  legacy Z-Push naming).
- Decouple WBXML codepage tables from `Horde_ActiveSync_Wbxml_Encoder` /
  `Decoder` into separate classes.
- Add field-definition metadata (e.g. maximum encoded size) on message maps.
- Introduce `Horde_ActiveSync_Protocol_Exception` and tighten the exception
  hierarchy.

### Request / response pipeline

- Split request parsing from handling (`Request_Parser` +
  `Request_Handler`); stream large inbound bodies instead of buffering.
- Replace `Horde_Controller_Request_Http` with a library-local HTTP request
  object; add a matching response object and move header logic out of
  `Horde_Rpc_ActiveSync`.
- **Interim (FRAMEWORK_6_0):** Sync-only chunked streaming in
  `Horde_Rpc_ActiveSync` ([#83](https://github.com/horde/ActiveSync/issues/83));
  full `horde/http` response object remains Horde 6.
- Move non-server helpers out of `Horde_ActiveSync` (truncation helpers,
  version negotiation utilities, etc.).
- Leverage horde/version

### State, storage, and identity

- Rename `Horde_ActiveSync_State_*` to `Horde_ActiveSync_Storage_*` (or
  extract a storage layer) — these classes already manage more than sync keys.
- Return `Horde_ActiveSync_Device` objects from `listDevices()` instead
  of SQL field hashes; accept device property names in filters.
- Eliminate static `Horde_ActiveSync::$_*` properties (logger, device,
  version).
- Unify `serverid` vs backend folder names: one map, server IDs everywhere
  inside the library; backend IDs only at the driver boundary.
- Fold `SyncCache` and per-collection state into the device object where
  practical.
- Implement `Horde_ActiveSync_SyncKey` as a first-class type.
- Replace the PHP `serialize()` blobs in `sync_data` / `cache_data` with a
  versioned, cheaper serialization format (deferred from
  [#88](https://github.com/horde/ActiveSync/issues/88); see
  [`sync-performance.md`](sync-performance.md) *Deferred work*).
- Dedicated columns (or tables) for hot SyncCache fields (`timestamp`,
  `lasthbsyncstarted`, per-collection synckeys) so partial reads and
  compare-and-swap writes replace blob merges — supersedes the interim
  dirty-field merge from #88 and overlaps “Stronger SyncCache CAS /
  partial-field save” above.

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

  **Done:** Persistent SyncCache `foldermap` (`backend_serverid` →
  `eas_folder_uid`) survives `clearFolders()`. FolderSync `synckey=0` no longer
  clears+saves an empty folders map mid-rebuild (Sql/Mongo `_resetDeviceState`);
  the live hierarchy is reconciled via `reconcileFolders()` after export.
  Collection synckeys are kept across that reset as well, so explicit PING
  requests keep monitoring the folders; `reconcileFolders()` drops the
  collections of folders that are gone.
  `getFolderUidToBackendIdMap()` prefers `foldermap`; Collections resolve UIDs
  via foldermap fallback when the folders cache entry is missing. Renames update
  foldermap in place; deletes prune map entries.

  Deterministic UID generation (#81) remains as a safety net when the map is
  empty (first sync / upgrade seed from `folders`). Opaque random UIDs for *new*
  map entries can replace deterministic derivation in a follow-up once foldermap
  has baked in production.

  **Optional follow-ups:**

  1. Switch new map entries to opaque (random) UIDs once foldermap is ubiquitous.
  2. Stronger SyncCache CAS / partial-field save to reduce last-write-wins under
     concurrent non-FolderSync writers.
  3. Fold into Horde 6 storage refactor — overlaps “Unify serverid vs backend
     folder names” and “Fold SyncCache into device object”.

  **Key code paths:** `SyncCache.php` (`foldermap`, `reconcileFolders`,
  `ensureFolderMap`), `State/{Base,Sql,Mongo}.php` (`getFolderUidToBackendIdMap`,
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
  workarounds. Some MOVEITEMS duplication issues were fixed in the past, but
  there is no general filter framework.
- Move mail send/forward/reply helpers from `Horde_Core_ActiveSync_Mail` into
  the activesync package behind injectable mailer/identity dependencies.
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
  as well (review note by ralflang on horde/Exception#6). Do not widen the
  `lib/` `Horde_Core_ActiveSync_Driver::_importFailure()` check on
  FRAMEWORK_6_0: a DB result that fails an enum check is also an
  `UnexpectedValueException` but a server problem (`Status 5`).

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
  proper Changes object can follow in Horde 6.
- Sync-reply objects per collection type; move logic out of
  `Horde_ActiveSync_Connector_Exporter_Sync`.
- Configuration builder for server/driver construction (Ping-related settings
  are no longer Ping-only).
- **Unify batch-size vectors:** `maximumwindowsize` (client WindowSize
  override, ping settings) and `maxmessagesperresponse` (streaming batch
  cap, #83) both feed the same export-loop bound via `min()`. They stay
  separate on FRAMEWORK_6_0 for rollback semantics (streaming cap must not
  leak into buffered mode), but the Sync options / configuration-builder
  refactor should collapse them into one batching policy.

### SMS

- Today SMS is deliberately stubbed: imports return `IGNORESMS_*` phantom
  UIDs so broken clients do not break email sync. Horde 6 should pass SMS
  collections to the backend and let it opt in/out instead of hard-coding
  ignores in `Horde_ActiveSync_Connector_Importer`.

### Miscellaneous

- Single logger access point (`Horde_ActiveSync_Debug` or similar) instead of
  injecting `Horde_Log_Logger` everywhere.
- `Horde_ActiveSync_Message_Date` (or shared date helper) for POOM date
  normalisation currently scattered in message classes.
- Device class hierarchy instead of one `Horde_ActiveSync_Device` with all
  properties.

## Recently completed

Verified in the 3.x / FRAMEWORK_6_0 tree as of 2026-06. Removed from the
active backlog; kept here so this file does not resurrect settled work.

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
- Partial step toward the Horde 6 “Request / response pipeline” and
  “Changes object” work — not a substitute for that refactor.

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
- Persistent SyncCache `foldermap` + FolderSync reconcile (see
  “Folder UID map vs volatile folder cache”).
- `FILTERTYPE_INCOMPLETETASKS`: pass FilterType to the driver; incomplete-only
  task sync in `horde/core` / `horde/nag`; no longer encode filter `8` as a
  Unix cutoff (avoids mail/calendar misconfiguration).
- `FOLDERSYNC_REQUIRED` loop guard: per-device counter in sync cache stops
  returning status `12` (SYNC) / `7` (PING) after five ignored responses;
  escalates to KEYMISMATCH / server error so broken clients can recover.
- SQL/Mongo row locks for parallel state access.
- `State_Sql` holds no DB transaction across backend calls: lock
  transactions are committed on acquire, so a failed backend statement no
  longer aborts the whole Sync on PostgreSQL (#109).
- Reject and repair corrupt `sync_data` on load/save.
- Separate PING watermark from SYNC modseq (iOS mail loop fix).
- Hardened initial-sync ACK and KEYMISMATCH on corrupt state.
- Meeting invitation RSVP / `MeetingResponse` improvements.

### Older but still relevant

- EAS 16 draft **sync** (create/edit drafts on device) since 2.36.0.
- MOVEITEMS duplicate-message fix.
- Multiple SYNC/PING/OPTIONS loop fixes for broken clients (see
  `doc/changelog.yml`).
