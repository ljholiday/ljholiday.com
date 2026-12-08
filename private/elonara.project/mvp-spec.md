# elonara_home_mvp_spec.md

## Overview

Elonara Home is a persistent spatial environment delivered through the web as an initial surface.

It establishes a two-layer system:

* a room layer anchored to the horizon
* a carry layer that moves with the user

The system is not organized as pages or applications. It is composed of objects that exist in space, maintain identity, and persist across sessions.

The MVP delivers a functional site that expresses this model clearly, without simulating full 3D or overextending feature scope.

---

## Objectives

* establish a persistent, spatially structured environment
* integrate Elonara Social as a live object within the environment
* provide immediate utility through calendar, weather, messages, and web access
* create a stable system users can return to and reuse without reconfiguration

---

## Non-Objectives (MVP)

* object sharing between users
* drag-and-drop layout editing
* full spatial locomotion
* multi-tab browser behavior
* external inbox integration
* algorithmic feeds
* notification systems
* mobile-specific UI optimization

---

## Spatial Model

Elonara Home is defined by two spatial layers with distinct behavior.

### room layer

The room layer is fixed to the horizon.

It represents persistent context and accumulated state. The user moves within this layer while it remains anchored.

Objects in the room layer:

* do not follow the user
* maintain stable positions
* define the structure of the environment

In MVP, the room layer contains:

* calendar_object
* weather_object
* messages_object

---

### carry layer

The carry layer remains in front of the user.

It represents active attention and immediate interaction. Its objects move with the user and remain accessible without reorientation.

In MVP, the carry layer contains:

* browser_object
* social_object

---

### movement model

The user moves within the room layer while the carry layer follows.

To reduce discomfort and simplify implementation, MVP movement may be constrained to lateral motion only.

Forward movement, depth navigation, and full spatial traversal are not required in this phase.

---

### core spatial invariant

The system must preserve a strict distinction between:

* anchored objects (room layer)
* carried objects (carry layer)

If this distinction collapses, the system becomes a conventional dashboard and loses its spatial model.

---

## System Structure

### layers

#### carry layer

* always in front of the user
* represents active interaction
* contains 2 objects in MVP
* does not persist position relative to environment

#### room layer

* fixed to the horizon
* user moves within it
* contains persistent objects
* no scrolling behavior

---

## Core Objects

Each object has:

* a fixed identity
* an anchor mode (carry or room)
* persistent state
* compact and expanded modes

---

### browser_object

anchor_mode: carry

#### purpose

provides access to web content within the environment

#### capabilities

* accept URL input
* attempt embedded rendering
* fallback to external open when blocked
* maintain last state

#### constraints

* single session only
* no tab system
* no complex history UI

#### state

* last_url
* last_title
* render_mode (embedded | external)
* updated_at

---

### social_object

anchor_mode: carry

#### purpose

provides access to Elonara Social within the environment

#### capabilities

* display recent items (chronological)
* display minimal presence indicators
* link to expanded social view

#### constraints

* no full interaction UI inside object
* no discovery or recommendation system

#### data source

adapter-based integration

#### state

* source_type (elonara | local)
* last_sync_at
* expanded (bool)

---

### calendar_object

anchor_mode: room

#### purpose

provides time awareness and upcoming commitments

#### capabilities

* display current month
* display next 7 days agenda
* link to expanded calendar view

#### constraints

* minimal event editing
* no shared calendars

#### state

* selected_date
* view_mode (month | agenda)

---

### weather_object

anchor_mode: room

#### purpose

anchors the environment in real-world conditions

#### capabilities

* display current weather
* display short forecast

#### state

* city
* timezone
* unit (F | C)

---

### messages_object

anchor_mode: room

#### purpose

provides internal communication visibility

#### capabilities

* display recent messages
* show unread count
* link to message center

#### constraints

* internal messaging only

#### state

* unread_count
* last_checked_at

---

## Layout Model (Web MVP Projection)

The web implementation approximates the spatial model.

### carry layer

* rendered as a fixed top band
* remains visible at all times
* contains browser_object and social_object

### room layer

* rendered as a fixed grid below carry layer
* objects have stable positions
* no infinite scroll

#### grid layout

left column:

* calendar_object

right column:

* weather_object (top)
* messages_object (bottom)

---

## Routes

### public

* /
* /signup
* /login
* /verify-email

### authenticated

* /home
* /social
* /calendar
* /messages
* /settings

---

## Authentication

### required fields

* username
* email
* password

### flows

#### signup

* create user
* send verification email

#### verify email

* token-based verification
* set email_verified_at

#### login

* session-based authentication

---

## Data Model

### users

* id
* username
* email
* password_hash
* email_verified_at
* created_at
* updated_at

---

### user_profiles

* user_id
* display_name nullable
* city nullable
* timezone nullable
* avatar nullable

---

### home_layouts

stores object state and spatial properties

* id
* user_id
* object_key
* anchor_mode (carry | room)
* position_x
* position_y
* width
* height
* state_json
* updated_at

---

### messages

* id
* sender_user_id
* recipient_user_id
* subject nullable
* body
* read_at nullable
* created_at

---

### calendar_events

* id
* user_id
* title
* starts_at
* ends_at nullable
* location nullable
* notes nullable
* created_at

---

## Social Integration

### abstraction

define interface:

* get_recent_items(user_id)
* get_presence(user_id)

### implementations

* ElonaraSocialSource
* LocalSocialSource

social_object depends only on this interface

---

## Object Lifecycle

### initialization

* default layout created on first login

### persistence

* object state stored in home_layouts

### rendering

* objects render from stored state
* fallback to defaults if missing

---

## Interaction Model

### navigation

* objects expand into full views via routes
* home remains central reference point

### visibility

* no hidden state
* no background queues
* no unseen notifications

---

## UI Constraints

* no infinite scrolling
* stable object positioning
* minimal animation
* no layout reflow
* clear visual distinction between carry and room layers

---

## External Dependencies

* weather API
* email delivery service

---

## Success Criteria

the MVP succeeds if a user can:

* sign up and verify email
* log in and access /home
* see stable carry and room layers
* interact with browser object
* view social content
* check messages, calendar, and weather
* return and find the environment unchanged

---

## Failure Conditions

* home behaves like a disposable page
* objects behave like widgets instead of stable entities
* system devolves into scrolling feed
* spatial distinction between layers is not perceived

---

## Next Phase (Post-MVP)

* object sharing
* layout customization
* deeper social integration
* cross-device rendering
* expanded object types

---
eof >>
