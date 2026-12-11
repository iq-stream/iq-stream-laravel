---
name: iq-stream-integration
description: Wire the iq-stream/iq-stream-laravel package into a Laravel application so an AI agent's answer streams from the backend to the browser through an IQ-Stream server. Use when the user asks to add IQ-Stream to a Laravel app, stream a Laravel AI SDK agent (or another agent framework such as Prism, Neuron AI, an LLM SDK or a custom loop) to the browser, mint IQ-Stream tickets or tokens, or set up the `iq-stream` broadcast connection.
---

# Integrating IQ-Stream in a Laravel application

IQ-Stream relays an AI agent's answer from the backend to the browser over Server-Sent Events. The Laravel package (`iq-stream/iq-stream-laravel`, namespace `IQStream\Laravel\`) is the backend half. It gives the app:

- the `IQStream` facade over one `IQStream\IQClient`, built from `config/iq-stream.php`: it mints the tickets browsers subscribe with, and publishes streams directly when the agent framework doesn't broadcast;
- the `iq-stream` broadcast connection: whatever is broadcast on an `IQStream\Laravel\StreamChannel` becomes a frame of that answer's stream, and every other channel goes to the app's previous connection (Reverb, Pusher, Ably...);
- a safety net: a stream whose answer never reached its last event is closed with `fail` once the job, request or command that ran it is over.

This skill teaches the moving parts and the rules that must hold. **The shape of the integration is yours to decide**: read the application first and fit each part into what it already has (routes, controllers or Livewire components, queue, frontend stack, agent classes, conversation storage). Don't import patterns the app doesn't use.

## The flow, in one picture

```
Browser ──"new message"──▶ Backend ──▶ IQStream::ticket()            (a new stream + its subscribe token)
   ▲                          │  ├─ starts the agent on new StreamChannel($ticket) ──▶ queue worker
   │                          │  └─ returns the ticket                                     │
   │                          ▼                                                             ▼
   └── subscribe(ticket.url) ◀──────── IQ-Stream server ◀──── `iq-stream` broadcaster ◀── agent events
```

Three things to wire, usually in three places:

1. **Mint**: the code that starts an answer makes a ticket (a new stream id + a short-lived subscribe token).
2. **Pass**: the ticket goes to the browser, which subscribes with it; the stream goes to whatever runs the agent.
3. **Connect**: the agent's events are published on that stream, from the first to the last.

## Before writing code: survey the app

Find out, and let the answers drive the design:

- **Agent framework**: Laravel AI SDK agents (`laravel/ai`, classes using `Promptable`)? Then the broadcast path of section 3 does the publishing. Another framework or a hand-written loop? Then the publisher path of section 3.
- **Broadcasting today**: the current `BROADCAST_CONNECTION`, and whether anything else is broadcast (`ShouldBroadcast` events, broadcast notifications, Laravel Echo in the frontend, `routes/channels.php`). This decides the fallback.
- **Queue**: `QUEUE_CONNECTION` and how workers run (Horizon, Supervisor, a platform's worker process). `sync` runs jobs inside the request.
- **Entry point**: which route, controller, Livewire action or API endpoint starts an answer today, and what it returns.
- **Frontend**: Blade with vanilla JS or Alpine, Livewire, Inertia (Vue, React, Svelte), a separate SPA, a mobile client? How does the page get data from the backend today?
- **Persistence**: where conversations and answers are saved (the SDK's conversation storage, the app's own tables). The stream is for live display; the saved answer is the source of truth once it ends.

If something essential is missing or ambiguous (no queue worker, an unclear frontend), ask the user rather than guess.

## 1. Install and configure

```bash
composer require iq-stream/iq-stream-laravel
```

PHP 8.3+, Laravel 12 or 13. The service provider and the `IQStream` facade are auto-discovered.

```dotenv
BROADCAST_CONNECTION=iq-stream

IQ_STREAM_URL=https://<region>.iq-stream.dev        # how the BACKEND reaches the server
IQ_STREAM_APP_KEY=my-app
IQ_STREAM_APP_SECRET=a-secret-of-at-least-32-bytes

# IQ_STREAM_BROADCAST_FALLBACK=reverb               # the connection every other channel keeps
# IQ_STREAM_PUBLIC_URL=https://stream.example.com   # only if browsers reach the server at another address
```

- **For Laravel AI SDK agents, `iq-stream` must be the default connection**: the SDK broadcasts on the default one. The package adds the connection to `broadcasting.connections` itself; no entry in `config/broadcasting.php` is needed. An app that only uses the publisher path of section 3 can leave `BROADCAST_CONNECTION` as it is.
- **If the app broadcasts anything else, set the fallback** to the connection it used before. Without one, every channel that isn't a stream goes to the null broadcaster and is dropped without an error. Channel authorization (`routes/channels.php`, `/broadcasting/auth`) is handed to the fallback too, so Echo keeps working unchanged.
- Streams need no `install:broadcasting`, Echo, Reverb or channel definitions: the ticket is what authorizes a browser.
- Add the variables to `.env.example` (or the app's equivalent) without real values. Never commit the secret, never send it to the browser.
- Rarer settings have variables too (`IQ_STREAM_CA_FILE` for a private CA, `IQ_STREAM_MIN_OPEN`); `php artisan vendor:publish --tag=iq-stream-config` shows them all.

## 2. Mint the ticket and pass it to the browser

Where an answer starts:

```php
use IQStream\Laravel\Facades\IQStream;

$ticket = IQStream::ticket();   // a new random stream + its subscribe token, valid for 1 hour by default
```

Inject `IQStream\IQClient` instead of the facade if that is the app's style. A `Ticket` has `streamId` (a `StreamId`; `->value` is the string), `token`, `url` (the subscribe URL, token included) and `expiresAt`. It is `JsonSerializable` as `{"streamId", "token", "url", "expiresAt"}`, the shape the browser client reads, and `toArray()` gives the same as an array.

Send it the way the app already talks to its frontend: a JSON response, an Inertia prop, a Livewire property or dispatched event (use `toArray()`), a value rendered into a Blade view.

Rules:

- **One ticket per answer.** Every new user message gets a new ticket, and so does a run that resumes after a tool approval. Never reuse a stream.
- **The browser must get the ticket before the answer is over.** So the agent must not run inside the request that returns the ticket: see section 3.
- **A ticket is a read capability** on one answer. Mint it behind the app's own auth, CSRF and rate limiting, and never log tokens or ticket URLs.
- **The stream id comes from `ticket()`**, never from user input. Store it with the message if the page may need to subscribe again later (reload, token expired): `IQStream::ticket(new StreamId($id))` re-issues a token for the same stream, after checking the user owns that conversation.
- `ttl:` sets the token's life in seconds; the server refuses more than its maximum (3600 by default).
- A browser that subscribes before the agent starts waits for it about 30 seconds (the server's default). If jobs can sit in the queue longer, call `IQStream::reserve($ticket->streamId)` right after minting, so the stream waits the server's idle timeout instead.

## 3. Connect the agent framework

### Laravel AI SDK agents: broadcast on the ticket's channel

Keep calling the SDK's own broadcasting methods, with a `StreamChannel` made from the ticket:

```php
use IQStream\Laravel\StreamChannel;

(new SalesCoach)->broadcastOnQueue($message, new StreamChannel($ticket));
```

- **`broadcastOnQueue()`** runs the agent in the SDK's queued job: the usual choice. **`broadcastNow()`** runs it where it is called: use it inside the app's own job or command, never in the request that returns the ticket. **Never `broadcast()`**: it queues every event as a job of its own, which this package doesn't support.
- **A real queue is required.** With `QUEUE_CONNECTION=sync` the job runs before the response leaves, so the page gets the ticket only once the answer is finished. If the app has no worker, tell the user before choosing a workaround.
- Everything else about the agent stays as the app has it: conversation memory (`forUser()`, `continue()`), attachments, provider and model arguments, `#[WithoutBroadcasting(...)]` to leave out events the page doesn't need.
- `broadcastOnQueue()` returns the queued job: `->then(fn ($response) => ...)` runs after the answer (to save it, if the app's conversation storage doesn't already), `->catch(fn (Throwable $e) => ...)` after a failure.

What the browser receives: each SDK event is one frame, **named after its type** (`stream_start`, `text_start`, `text_delta`, `reasoning_delta`, `tool_call`, `tool_result`, `stream_end`...), with the SDK's own array as JSON data (`type`, `invocation_id`, and the event's fields). For the exact fields, read `toArray()` of the classes in `vendor/laravel/ai/src/Streaming/Events/`.

How streams end, with no code of yours:

- `stream_end` closes the stream with `end`; the SDK job's `stream_failed` closes it with `fail`.
- If the code running the agent throws before the last event, the stream is closed with `fail` when the job, request or command is over.
- If the server refuses a stream or can't be reached, a `BroadcastException` is reported once through the app's exception handler, the browser is told when the server can be reached, and the agent still finishes its answer. A frame over 64 KiB is reported and skipped; the stream goes on.

### Any other agent framework: use the publisher

Prism, Neuron AI, an LLM provider's SDK or a hand-written loop doesn't broadcast through Laravel, so publish directly, in the app's own queued job. Hand the job the stream id string (`$ticket->streamId->value`), not the ticket: the token belongs to the browser.

```php
use IQStream\Exceptions\IQError;
use IQStream\Laravel\Facades\IQStream;
use IQStream\StreamId;

$publisher = IQStream::publisher(new StreamId($this->streamId));   // the connection opens now

try {
    foreach ($agentStream as $chunk) {
        $publisher->send(json_encode(['delta' => $chunk->text]));    // one frame, delivered at once
    }
    $publisher->close();                                            // the browser gets `end`
} catch (IQError $error) {
    report($error);   // streaming failed and the browser was told: let the agent's work finish
}
```

- **Generators**: loop and `send()` as above. **Callbacks or listeners**: create the publisher before the run, `send()` from the callback, `close()` after the run returns.
- **Choose the payload deliberately**: map the framework's chunks to a small, stable JSON shape the frontend agrees on, rather than dumping internal objects. An optional event name (`$publisher->send($json, 'tool_call')`, 1 to 64 characters of `A-Za-z0-9_.-`) separates kinds; unnamed frames are the simplest for the browser.
- One frame holds at most 64 KiB: a bigger one throws `IQStream\Exceptions\FrameTooLarge` at once and the publisher stays usable, so trim or split large tool outputs.
- In the job's `failed()` method, `IQStream::closeStream(new StreamId($this->streamId))` closes the stream with `fail` so the browser hears of it at once (a stream already closed is left as it is). `$publisher->close(\IQStream\Outcome::Fail)` is how the app itself says an answer failed.
- A stream closes once and can't be published again, so give the job a single try (`public $tries = 1;`, as the SDK's own job does). The same holds for an app's own job that calls `broadcastNow()`.
- Long tool calls are fine; for silences of more than about three minutes, call `$publisher->keepalive()` now and then.

## 4. Read the stream in the browser

```bash
npm install @iq-stream/iq-stream
```

**Named frames must be listened to by name.** `EventSource` delivers a named event only to a listener for that name, and the SDK path names every frame. Either use the `fetch` source, which delivers every name and sends the token in a header rather than the URL:

```js
import { subscribe } from '@iq-stream/iq-stream/client';
import { fetchSource } from '@iq-stream/iq-stream/fetch';

const subscription = subscribe(({ lastEventId, url }) => fetchSource(url ?? ticket.url, { lastEventId }), {
  onFrame: (frame) => {
    const event = JSON.parse(frame.data);
    if (frame.event === 'text_delta') appendToAnswer(event.delta);
  },
  onClose: (outcome) => {
    // 'end': complete · 'fail': not finished (outcome.reason) · 'gone': frames this tab missed no longer exist,
    // load the saved answer · 'refused': the server didn't accept the subscription (bad or expired token,
    // too many subscribers...) · 'closed': subscription.close() was called here
  },
});
```

or pass the names the page handles: `subscribe(ticket.url, handlers, { events: ['text_delta', 'tool_call', 'stream_failed'] })`. A plain `new EventSource(ticket.url)` needs one `addEventListener()` per name; its `onmessage` sees only unnamed frames.

Fit this into the frontend the app actually has: a composable or hook in an SPA, an Alpine or Stimulus controller, a module that a Livewire component starts after it receives the ticket. Then:

- The page may subscribe before the agent starts or while it runs: the server replays what it missed.
- Call `subscription.close()` when the component unmounts or the page leaves; a stream takes a limited number of subscribers.
- For tokens that may expire mid-answer, `retry: { attempts, refresh }` in the third argument reopens with a fresh URL from a backend route that re-issues the ticket.

## Rules that must always hold

- The app secret and the `IQClient` stay on the backend. The browser only ever sees a ticket.
- With SDK agents, `iq-stream` is the default broadcast connection, and the fallback is set whenever the app broadcasts anything else.
- One stream per answer; its id comes from `ticket()`, never from user input.
- The ticket reaches the browser before the answer is over: the agent runs on a real queue (or another process), not in the request that returns the ticket.
- SDK agents use `broadcastOnQueue()` or `broadcastNow()`, never `broadcast()`.
- The browser listens to every frame name it renders.
- No second SSE endpoint, polling loop or Echo channel for the same answers: IQ-Stream replaces them for live answers.

## Verify the integration

1. Clear cached config if the app caches it (`php artisan config:clear`), and make sure a worker runs (`php artisan queue:work`, Horizon...).
2. Start an answer through the app and capture the ticket. `curl -N "<ticket url>"` shows each frame as it is published (`event: text_delta`...) and ends with `iq:end`.
3. Load the page: the answer renders as it is generated; a reload mid-answer catches up if you implemented re-subscribing.
4. If the app broadcasts anything else, check it still arrives (an Echo notification, a presence channel): that proves the fallback.
5. Make the agent fail (an invalid provider key in a dev environment): the page receives `stream_failed` and `onClose` gets `fail`.
6. Run the app's test suite and static analysis, and add tests in the app's style. `IQStream::ticket()` signs locally and needs no server, only the variables set in the test environment (a secret of 32 bytes or more). Fake the agent the SDK's way and keep broadcasting off the network in tests (for example `BROADCAST_CONNECTION=null`).
