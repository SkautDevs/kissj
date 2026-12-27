# KISSJ API contract

`openapi.yaml` describes the `/v3` JSON API that apps use to talk to KISSJ. It is read by the people who write
those apps. It is generated from attributes in the code: never edit it by hand, run `composer openapi`.
The fields of requests and responses live only in the YAML.

## Client types and credentials

Every operation has one tag, the type of client that calls it.

| Tag      | Client                                   | Credential                      |
|----------|------------------------------------------|---------------------------------|
| `event`  | eventApp, the self-service app           | `eventKey`, `deviceSession`     |
| `entry`  | the entry app at the event gate          | `entryKey`, see below           |
| `vendor` | the security and medical scanners        | `securityKey` or `medicalKey`   |
| `public` | anyone                                   | none                            |
| `deal`   | a training or a form reporting a deal    | the token of the deal in path   |

A key belongs to one client of one event and is sent as `Authorization: Bearer <key>`. The event is found by the
key. A client can have an end; after it, its key gives 401 like an unknown key. Each operation lists the keys it
accepts, any other key gives 401. The route `entry` (`POST /v3/entry/code/{entryCode}`) finds the code only inside
the event of the entry key. Only `medicalKey` fills the health fields of the vendor lookup.

Operations that act for one participant also need `deviceSession`: a device session token in the header
`X-Kissj-Device-Session`, sent together with the `eventKey`. eventApp gets the token by pairing a device or by trading
a login token, see the two flows below. The token belongs to one participant. It stays valid for six months after its
last use, until it is revoked, the participant is cancelled or the event has no current eventApp client. The image
routes of programmes are tagged `event` but need no credential: the random filename is the capability.

## Conventions

- Bodies are JSON when there is a body, except images and a few plain text errors; some statuses answer with an
  empty body, see the YAML.
- A wrong or missing key or device session gives 401. Its body is empty or a plain text reason whatever the
  `Content-Type` says, it is not meant for parsing.
- Clients must ignore properties they do not know. New properties can appear in any minor version.
- Texts for a person, such as names and the `message` of a refusal, come in the language of the request: the best
  match of its `Accept-Language` header among the languages of the event the key belongs to. Without the header or
  a match they come in the first language of the event. A request without a key gets Czech.
- There is no push. Apps poll.

## Flows

The entry app:

1. Call `entry-list` to get the participants of the event, grouped by role. Group leaders carry their members.
2. At the gate, call `entry` with the code from the ticket, or `entry-participant-from-web-app` or
   `entry-group-from-web-app` with an identifier from the list.
3. When someone leaves, call `leave-participant-from-web-app` or `leave-group-from-web-app`.

Device pairing in eventApp:

1. Call `device-api-pairing-start` with an identifier of the device. Show the participant the user code and the
   verification URL. The URL carries the user code as `code`.
2. The participant logs in to KISSJ and opens the URL. The dashboard shows the user code and asks whether it is the one
   the app shows; confirming it approves the pairing. Without `code` in the address the participant enters the user
   code by hand. Keep the user code visible in the app: a participant who logs in to KISSJ only after opening the URL
   loses `code` on the way and has to enter it by hand. KISSJ never approves a pairing just because the URL was opened.
3. Meanwhile call `device-api-pairing-poll` with the device code, no sooner than the interval. Once the answer is
   `approved`, keep its session token on the server and send it as `deviceSession` from then on. Stop polling
   after this answer: a repeat poll within a minute returns a new token and the earlier one stops working.
4. If the answer is `expired`, start a new pairing.
5. When the participant logs out, call `device-api-session-revoke`. A 401 on a session call with a valid
   `eventKey` means the session has ended.

Login by a KISSJ address in eventApp:

1. The participant logs in to KISSJ and asks on the dashboard for a one-time address of eventApp. KISSJ shows it as
   a QR code and a button. The address is `prihlaseni?kod=<login token>&ucastnik=<participant id>` under the address of
   the event in eventApp. With `ucastnik` the app can skip its question when the phone is already logged in as that
   participant. The number is no secret and proves nothing: only the login token tells who the participant is.
2. The phone opens the address. Show a page with one button and use the token only once the participant taps it: a link
   preview or a prefetch must not use the token up.
3. Call `device-api-login-exchange` with the token from the address. If the answer is `approved`, keep its session
   token on the server and send it as `deviceSession` from then on, the same as after a pairing.
4. If the answer is `expired`, the token is unknown, used, older than five minutes or of another event, or the
   participant may no longer use eventApp. The participant opens a new address in KISSJ or pairs the device. A lost
   `approved` answer is not repeated.
5. The login token is a secret: keep it out of logs and error reports. A malformed one answers 400 with the plain text
   `Invalid loginToken`.

Programme enrolment in eventApp:

1. Call `programme-api-list` to show the sections, places and programmes and the enrolment window. A programme with
   `isOpen` has no capacity: anyone can come, and a participant can add it to their programmes. A block is a run of
   programmes that take enrolment and overlap in time, whatever their sections, and picking in it is required when at
   least one of its programmes is in a section with `isRequired`.
2. Call `programme-api-occupancy` to show the free places. It is apart from the list because it changes with every
   enrolment, so cache it for seconds only. Auto-enrolled and open programmes are not in it.
3. Call `programme-api-participant-by-session` to show the participant and the programmes they are enrolled in.
4. Call `programme-api-enrol` or `programme-api-withdraw` for one programme. To change a pick in one step, call
   `programme-api-swap` for the new programme with the programmes to leave in `withdrawFrom`: either everything
   changes or nothing does. A refusal answers 400 with `error`, a code listed in the operation, and `message`, a
   text for a person. A malformed `withdrawFrom` answers 400 too, but with the plain text `Invalid withdrawFrom`
   instead of the `error` and `message` pair. Two programmes that overlap in time are in `conflict` when both have a
   capacity and neither is auto-enrolled. From the start of a programme on, all three calls answer `started`. An open
   programme is added and left by enrol and withdraw too, also outside the enrolment window; a swap always needs the
   window.
5. A programme with `isPaid` costs money for some of its roles. The list is public to an unpaired reader, so it says no
   amount. What a programme costs the paired participant is in `offers` of `programme-api-participant-by-session`, a
   programme meant for them that has not started and has no offer is free for them. Show the price and `due`, and once
   the participant agrees send `price` back as `confirmedPrice` in enrol or swap: any other number, or none, answers
   `priceNotConfirmed`, then read the offers again. A malformed `confirmedPrice` answers 400 with the plain text
   `Invalid confirmedPrice`. The leader of a patrol or a technical team pays for the whole group at once. The order of a
   single member is paid by the leader too, but it is listed only in the member's own session, not in the leader's. The
   enrolment makes an order, listed in `orders`. While it is `waiting`, the place is held and `payment` says how to pay;
   the participant can still leave, which cancels the order. Once it is `paid`, withdraw from the programme and a swap
   out of it answer `paidLocked`. An order that nobody pays in time becomes `expired` and its place is released, the
   participant can enrol again. An order becomes `paid` only when the bank payment reaches KISSJ, so poll for it.
6. To reach the participants of one programme, role or subcamp, call `programme-api-programme-participants`,
   `participant-api-roles` or `participant-api-subcamps`. To remind those who have not finished a deal, call
   `participant-api-deals`. To remind those who have not picked their programmes yet, call
   `programme-api-enrolments`: it lists every paid participant with the programmes they are enrolled in, and which
   picks in required blocks are missing is for the app to work out from the list.
7. Load the images of programmes directly from the URLs in the list.

## Versioning

The whole API has one version, `info.version` in the YAML, and it follows semantic versioning.

- Major: a breaking change. Removing or renaming a route, parameter or property, narrowing a type or an enum,
  making an optional input required, changing the meaning of a value.
- Minor: a compatible addition. A new route, an optional input, a new response property, a new enum value
  in a response.
- Patch: a change of documentation only.

Expand first and contract later: add the new form, let the apps move, then remove the old one. Nothing is removed
while an event that uses it is running. The history of the contract is `git log -p api/openapi.yaml`.

## Not in the contract

Three routes under `/v3` are used only by the first-party web client, not by apps: `admin-change-note`,
`admin-approve-json` and `admin-confirm-payment-json`. They can change without a version.
