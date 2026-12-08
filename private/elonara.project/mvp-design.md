# Elonara Home MVP Design Doc

Source foundation: the current MVP spec defines a two-layer spatial model, the object set, the initial routes, and the persistence requirement that the environment remain stable across sessions.

## Purpose

This document translates the MVP product spec into an implementation design.

The question is not "what could exist later". The question is "what must exist for the MVP to function as a coherent system".

The MVP is successful when a user can create an account, verify it, log in, land in `/home`, and encounter a persistent environment composed of two visibly different layers:

- a carry layer that remains in front of the user
- a room layer that remains anchored and stable

That environment must expose five functioning objects:

- `browser_object`
- `social_object`
- `calendar_object`
- `weather_object`
- `messages_object`

It must also preserve enough state that returning users find the environment materially unchanged. This persistence requirement is one of the core system invariants in the source spec.

## MVP boundary

What we are building:

- a web application with authenticated user accounts
- a `/home` surface that expresses the two-layer model
- five objects with clear identities and bounded capabilities
- minimal supporting pages for expanded interaction
- persistent layout and object state
- a thin integration path to Elonara Social
- basic weather and email verification infrastructure

What we are not building:

- spatial 3D rendering
- drag-and-drop room editing
- object sharing between users
- external email inbox sync
- a full browser product
- algorithmic ranking or discovery systems
- mobile-optimized headset-specific rendering

Those exclusions are already implied by the source spec and should be treated as hard scope boundaries for MVP.

## System invariants

These are the design constraints that must survive implementation.

### 1. Carry and room must be visually and behaviorally distinct

If both layers behave like ordinary page sections, the product collapses into a normal dashboard.

The carry layer must:

- remain visible while the user uses `/home`
- visually read as foreground or "with me"
- contain exactly the active-attention objects for MVP

The room layer must:

- present stable object positions
- visually read as anchored or environmental
- not scroll like a feed of cards

### 2. Objects are entities, not disposable widgets

Each object needs:

- a stable object key
- a bounded responsibility
- object-specific persistent state
- compact and expanded modes or equivalent drill-in behavior

### 3. Home is a persistent environment, not a landing page

On first login, defaults are created.

On later logins, the system must render from stored state where available and fall back only when stored state is missing or invalid. This behavior is explicitly required by the source spec.

### 4. The MVP must be immediately useful

The system is not just a demonstration of the model. It must solve real daily tasks:

- see weather
- see time and upcoming events
- see messages
- access social context
- access the web

## What must be built

The MVP requires eight implementation layers.

### 1. Authentication and account lifecycle

This is required because `/home` is authenticated, persistence is user-specific, and email verification is part of the defined flow.

Required capabilities:

- signup with username, email, password
- password hashing
- verification token generation and storage
- verification email delivery
- token verification endpoint
- login with session creation
- logout
- auth middleware / guard for authenticated routes

Required pages:

- `/signup`
- `/login`
- `/verify-email`

Required backend pieces:

- `AuthController`
- `VerificationController`
- `SessionController`
- `UserRepository`
- `PasswordHasher`
- `VerificationTokenService`
- `EmailService`

Required tables:

- `users`
- optional `email_verification_tokens` if not embedded elsewhere
- `user_profiles`

### 2. Home surface and layout system

This is the center of the MVP.

Required capabilities:

- render `/home` only for authenticated users
- render carry and room layers separately
- pull per-user object state from persistence
- create default object records on first login if missing
- keep positions stable across sessions
- support compact object rendering on home
- support click-through into expanded views

Required frontend pieces:

- `HomePage`
- `CarryLayer`
- `RoomLayer`
- `ObjectShell`
- object components for each of the five MVP objects

Required backend pieces:

- `HomeController`
- `HomeLayoutService`
- `HomeLayoutRepository`
- `DefaultLayoutFactory`

Required table:

- `home_layouts`

### 3. Object framework

Even though there are only five objects in MVP, they should not be implemented as five unrelated special cases.

Required abstraction:

- object definition registry
- object renderer contract
- object state serializer / deserializer
- object expansion route mapping

Minimum interface shape:

- `object_key()`
- `anchor_mode()`
- `load_state(user_id)`
- `render_compact(user_id, state)`
- `expanded_route()`

Without this layer, the system will be harder to grow and the identity of objects will degrade into page-specific fragments.

### 4. Browser object

This object exists in the carry layer and provides immediate web access. The source spec defines embedded rendering with fallback to external open, plus persistence of the last state.

Required capabilities:

- input for a URL or URL-like string
- normalize user input into a usable URL
- attempt embedded display using `iframe` where allowed
- detect or gracefully handle blocked framing
- offer "open externally" fallback
- persist `last_url`, `last_title`, `render_mode`, `updated_at`

MVP simplification:

- no tabs
- no advanced navigation chrome
- no browsing history UI beyond the current URL state

Required backend pieces:

- `BrowserStateService`
- `UrlNormalizer`

Required frontend pieces:

- `BrowserObjectCompact`
- `BrowserFrame`
- `OpenExternalAction`

State location:

- store inside `home_layouts.state_json` for `browser_object`

### 5. Social object

This object is the MVP bridge into Elonara Social. The source spec intentionally defines it as adapter-driven rather than tightly coupling the home surface to one implementation.

Required capabilities:

- fetch recent chronological social items for the user
- fetch minimal presence indicators if available
- render compact social preview in carry layer
- link to `/social` expanded view

Required abstraction:

- `SocialSourceInterface`
  - `get_recent_items(user_id)`
  - `get_presence(user_id)`

Required implementations:

- `ElonaraSocialSource`
- `LocalSocialSource`

This matters because the MVP should still function if direct live integration is not ready on day one. The adapter boundary keeps the object contract stable while allowing the source to evolve.

Required backend pieces:

- `SocialController`
- `SocialObjectService`

Required frontend pieces:

- `SocialObjectCompact`
- `SocialPage`

### 6. Calendar system

The source spec requires a current month view, a 7-day agenda, and an expanded calendar route. Editing is explicitly minimal.

Required capabilities:

- create calendar events
- display current month summary
- display next 7 days agenda
- switch `view_mode` between month and agenda
- persist selected date and view mode

Required routes:

- `/calendar`

Required backend pieces:

- `CalendarController`
- `CalendarService`
- `CalendarEventRepository`

Required frontend pieces:

- `CalendarObjectCompact`
- `CalendarPage`
- `MonthView`
- `AgendaView`
- minimal event create/edit form

Required table:

- `calendar_events`

### 7. Weather system

The source spec defines weather as an anchoring object tied to real-world conditions and requires current conditions plus a short forecast.

Required capabilities:

- determine city/timezone from profile or settings
- fetch current weather from a third-party API
- fetch short forecast
- cache API results to reduce request volume
- persist display preferences: city, timezone, unit

Required backend pieces:

- `WeatherService`
- `WeatherProviderClient`
- `WeatherCache`

Required frontend pieces:

- `WeatherObjectCompact`
- optional lightweight detail view inside `/settings` or inline expansion

Data location:

- display preferences in profile or object state
- fetched weather should not be written as durable user state unless cached separately

### 8. Internal messaging system

The source spec defines internal messaging only, recent messages, unread count, and a route to a message center. No external inbox integration is in MVP.

Required capabilities:

- send message from one user to another inside the system
- list recent received messages
- mark read
- compute unread count
- render compact message preview on `/home`
- provide expanded `/messages` page

Required routes:

- `/messages`
- optional `/messages/new`

Required backend pieces:

- `MessagesController`
- `MessageService`
- `MessageRepository`

Required frontend pieces:

- `MessagesObjectCompact`
- `MessagesPage`
- `MessageThreadList` or single-inbox list
- simple compose form

Required table:

- `messages`

## Routes that must exist

The source spec already gives a route set. Below is the implementation interpretation.

### Public routes

- `GET /` - public explanation or entry surface
- `GET /signup` - signup form
- `POST /signup` - create account and send verification email
- `GET /login` - login form
- `POST /login` - authenticate and create session
- `GET /verify-email` - verify token and activate email

### Authenticated routes

- `POST /logout` - destroy session
- `GET /home` - render the two-layer environment
- `GET /social` - expanded social view
- `GET /calendar` - expanded calendar view
- `POST /calendar/events` - create event
- `POST /calendar/events/{id}` or `PATCH` equivalent - update minimal event data
- `GET /messages` - message center
- `POST /messages` - send internal message
- `POST /messages/{id}/read` - mark message read
- `GET /settings` - profile and environment preferences
- `POST /settings` - update profile, city, timezone, weather unit, possibly home preferences

Optional but useful internal API routes if using asynchronous UI updates:

- `GET /api/home/layout`
- `POST /api/home/layout`
- `GET /api/weather`
- `GET /api/social`

For MVP, server-rendered routes with small progressive enhancement are probably enough.

## Data model that must exist

The source spec names the baseline data structures. The MVP needs them with a few practical additions.

### users

Required fields:

- `id`
- `username`
- `email`
- `password_hash`
- `email_verified_at`
- `created_at`
- `updated_at`

Recommended additions:

- `status` if account states matter later
- unique indexes on `username` and `email`

### user_profiles

Required fields:

- `user_id`
- `display_name`
- `city`
- `timezone`
- `avatar`

This is where the weather system and display naming can anchor.

### home_layouts

This is the core persistence table because it stores object anchoring, size, position, and object state. The source spec defines this table explicitly.

Required fields:

- `id`
- `user_id`
- `object_key`
- `anchor_mode`
- `position_x`
- `position_y`
- `width`
- `height`
- `state_json`
- `updated_at`

Recommended constraints:

- unique `(user_id, object_key)`
- validation that `anchor_mode` matches the registered object definition

### messages

Required fields:

- `id`
- `sender_user_id`
- `recipient_user_id`
- `subject`
- `body`
- `read_at`
- `created_at`

Recommended additions:

- `updated_at`
- indexes on recipient and unread lookups

### calendar_events

Required fields:

- `id`
- `user_id`
- `title`
- `starts_at`
- `ends_at`
- `location`
- `notes`
- `created_at`

Recommended additions:

- `updated_at`
- index on `(user_id, starts_at)`

### optional supporting table: email_verification_tokens

If verification tokens are not embedded elsewhere:

- `id`
- `user_id`
- `token_hash`
- `expires_at`
- `created_at`
- `used_at`

## Core backend modules

To make the MVP function cleanly, the backend should be split into a few durable modules.

### Account module

Responsibilities:

- signup
- login/logout
- email verification
- profile updates

### Home module

Responsibilities:

- first-login initialization
- loading layout state
- rendering object composition for `/home`
- saving object state when needed

### Object module

Responsibilities:

- object registry
- anchor mode validation
- state defaults
- object-specific render delegation

### Social module

Responsibilities:

- adapter interface
- Elonara source implementation
- local fallback implementation
- social preview generation

### Calendar module

Responsibilities:

- event CRUD limited to MVP scope
- agenda generation
- month grid generation

### Messaging module

Responsibilities:

- inbox queries
- send message
- unread count
- read state transitions

### Weather module

Responsibilities:

- provider calls
- caching
- normalization to internal display format

## Core frontend pieces

The frontend does not need to be elaborate, but it must express the model clearly.

### Required top-level views

- `PublicHomeView`
- `SignupView`
- `LoginView`
- `VerifyEmailView`
- `AuthenticatedHomeView`
- `SocialView`
- `CalendarView`
- `MessagesView`
- `SettingsView`

### Required layout components

- `SiteShell`
- `HomeShell`
- `CarryLayer`
- `RoomLayer`
- `ObjectCard` or `ObjectShell`

### Required object components

- `BrowserObject`
- `SocialObject`
- `CalendarObject`
- `WeatherObject`
- `MessagesObject`

### UI behaviors that matter

- carry layer remains visible
- room layer object positions do not jump around
- no infinite scrolling on `/home`
- object cards feel stable rather than ephemeral
- expanded routes are reachable with one click

## First-login initialization flow

This flow is critical because the product promise is persistence.

1. User signs up.
2. System creates `users` row and optional profile row.
3. System sends verification email.
4. User verifies email.
5. User logs in.
6. On first authenticated visit to `/home`, system checks for `home_layouts` rows.
7. If none exist, system creates default objects with default states and positions.
8. `/home` renders from those stored rows.
9. On later visits, `/home` renders from stored rows again.

If step 7 is skipped and defaults only live in code, the persistence model is weaker than the product claims.

## Required default layout

The source spec already gives the MVP projection: carry band on top, room grid below, calendar left, weather top-right, messages bottom-right.

The system should materialize this as stored defaults.

### Carry layer defaults

- `browser_object`
- `social_object`

### Room layer defaults

- `calendar_object`
- `weather_object`
- `messages_object`

Example default ordering logic:

- carry positions are relative within the carry band and not environment coordinates in the 3D sense
- room positions are stable grid coordinates within the room layout

For MVP, `position_x` and `position_y` can simply map to grid slots rather than freeform coordinates.

## Persistence model

The source spec uses `home_layouts` as the storage model for object state and spatial properties.

For MVP, persistence should be split conceptually into two categories.

### Layout persistence

Stored in `home_layouts`:

- object placement
- width and height if adjustable
- anchor mode
- per-object state blob

### Domain persistence

Stored in domain tables:

- messages in `messages`
- events in `calendar_events`
- user profile in `user_profiles`

This distinction matters. The home environment should not become the system of record for all domain data.

## External dependencies

The source spec lists two hard external dependencies: weather API and email delivery service.

### Weather provider

Needed for:

- current conditions
- short forecast

Design requirement:

- provider should sit behind an internal client interface so it can be swapped later

### Email delivery

Needed for:

- verification email delivery
- optional future message notifications, though not part of MVP

Design requirement:

- email sending failures must be surfaced operationally
- verification flow should not silently fail

## What can be stubbed versus what must be real

This is the most practical way to keep scope under control.

### Must be real in MVP

- account creation
- email verification
- login sessions
- `/home` rendering
- stable carry and room layer distinction
- persistent layout rows
- weather data fetch
- internal messages data model and basic send/read flow
- calendar event storage and agenda rendering

### Can be thin but real

- social integration through a local adapter first
- browser object with simple iframe + external fallback
- settings page with only city, timezone, unit, display name

### Can be stubbed temporarily if needed

- presence indicators in social object
- rich calendar editing
- avatar upload
- browser title extraction beyond basic best effort

## Implementation order

This is the minimum sequence that reduces rework.

### Phase 1 - Foundation

Build:

- routing shell
- auth system
- database migrations for users, profiles, home layouts, messages, calendar events
- session middleware

Deliverable:

- user can sign up, verify, log in, and reach protected routes

### Phase 2 - Home environment skeleton

Build:

- `/home`
- carry layer container
- room layer container
- default layout creation
- object registry
- empty object shells

Deliverable:

- authenticated user sees a stable two-layer home with placeholder objects

### Phase 3 - Real object functionality

Build:

- browser object
- social object backed by local or adapter source
- calendar object and `/calendar`
- weather object with provider integration
- messages object and `/messages`

Deliverable:

- every object does its minimum job

### Phase 4 - Persistence and polish

Build:

- per-object state persistence
- unread count handling
- calendar view mode persistence
- browser last URL persistence
- settings page for city/timezone/unit
- visual distinction tuning between carry and room

Deliverable:

- system feels stable and returnable

## Acceptance criteria by object

### browser_object

Accept when:

- user enters a URL and sees an attempted embedded result
- blocked embeds offer external open
- last URL persists across sessions

### social_object

Accept when:

- user sees recent social items in chronological order
- object links to `/social`
- object can run from adapter source without hard dependency on one backend path

### calendar_object

Accept when:

- user sees current month summary and upcoming agenda
- user can add at least one event
- selected view mode persists

### weather_object

Accept when:

- object shows current weather and short forecast
- weather location comes from stored user preference

### messages_object

Accept when:

- user sees recent messages and unread count
- user can open `/messages`, read messages, and send a message to another user

## Architectural choices that matter

A few decisions will determine whether this MVP ages well.

### Server-rendered first is the safer default

Because the MVP is about structure and persistence, not high-frequency client interactivity, server-rendered routes with modest JavaScript are enough.

This reduces complexity in:

- auth flow
- route protection
- initial rendering
- SEO for public pages
- long-term maintainability

### Use an adapter boundary around social and weather

Anything external or semi-external should be behind an interface.

That keeps the home object contract stable even if:

- Elonara Social changes
- the weather provider changes
- local fallback data is needed during development

### Treat object keys as stable product nouns

Do not let keys drift. Use explicit keys like:

- `browser_object`
- `social_object`
- `calendar_object`
- `weather_object`
- `messages_object`

These keys become the backbone for:

- persistence
- layout initialization
- rendering selection
- future migration logic

## The actual minimum build list

If you strip all abstraction down to the essentials, this is what must exist before the MVP can be called functional.

### Database

- users table
- user_profiles table
- home_layouts table
- messages table
- calendar_events table
- optional email verification tokens table

### Backend

- signup/login/logout/verify flows
- session auth middleware
- home controller
- default layout initializer
- object registry
- weather service
- social adapter interface plus one working implementation
- messages service
- calendar service

### Frontend

- public entry page
- signup page
- login page
- verify email page
- home page with clear carry/room distinction
- social page
- calendar page
- messages page
- settings page
- five working home objects

### Infrastructure

- database
- email delivery
- weather API credentials
- session storage

## Bottom line

To make the MVP function, you do not need a full AR system, a full social network client, or a full browser.

You need a durable web application that expresses the spatial model clearly and truthfully.

That means building:

- a real account system
- a real persistent home surface
- a real object model
- five real but narrow objects
- two external integrations
- enough state persistence that the environment survives the user leaving and returning

That is the minimum viable implementation that preserves the product idea instead of reducing it to a conventional dashboard with themed cards.
