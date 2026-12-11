# IQ-Stream for Laravel AI SDK

Stream the answers of your [Laravel AI SDK](https://github.com/laravel/ai) agents to the browser through [IQ-Stream](https://iq-stream.dev). You keep calling the SDK's own `broadcastOnQueue()`, and the page shows each answer as the model writes it.

You need PHP 8.3 or later, Laravel 12 or 13 with the Laravel AI SDK, an IQ-Stream server your app can reach, and the key and secret of an app on that server.

## Start with one prompt

```
Install iq-stream/iq-stream-laravel with Composer, then read https://raw.githubusercontent.com/iq-stream/iq-stream-laravel/main/skills/iq-stream-integration/SKILL.md and follow it to wire the library into this application.
```

## 1. Install the package

```bash
composer require iq-stream/iq-stream-laravel
```

## 2. Configure it

Add the server's address and your app's credentials to `.env`, and make `iq-stream` your broadcast connection:

```dotenv
BROADCAST_CONNECTION=iq-stream

IQ_STREAM_URL=https://<region>.iq-stream.dev
IQ_STREAM_APP_KEY=my-app
IQ_STREAM_APP_SECRET=a-secret-of-at-least-32-bytes
```

If your app already broadcasts with Reverb, Pusher or Ably (notifications, chats, presence channels), name that connection too. Those channels keep working exactly as before, `routes/channels.php` and Laravel Echo included:

```dotenv
IQ_STREAM_BROADCAST_FALLBACK=reverb
```

## 3. Stream an answer

Make a ticket for each answer, broadcast the agent on the ticket's `StreamChannel`, and send the ticket to the page:

```php
use App\Ai\Agents\SalesCoach;
use Illuminate\Http\Request;
use IQStream\Laravel\Facades\IQStream;
use IQStream\Laravel\StreamChannel;

class ChatController
{
    public function __invoke(Request $request)
    {
        $ticket = IQStream::ticket();

        (new SalesCoach)->broadcastOnQueue(
            $request->input('message'),
            new StreamChannel($ticket),
        );

        // {"streamId": ..., "token": ..., "url": ..., "expiresAt": ...}
        return response()->json($ticket);
    }
}
```

The agent runs in your queue, so keep a worker running with `php artisan queue:work`.

## 4. Show it in the page

Read the ticket with the browser client of [`@iq-stream/iq-stream`](https://www.npmjs.com/package/@iq-stream/iq-stream):

```js
import { subscribe } from '@iq-stream/iq-stream/client';

const ticket = await (await fetch('/chat', { method: 'POST', body })).json();

subscribe(ticket.url, {
  onFrame: (frame) => {
    const event = JSON.parse(frame.data);

    if (frame.event === 'text_delta') {
      appendToAnswer(event.delta);
    }
  },
  onClose: (outcome) => {
    if (outcome.type === 'fail') {
      showError('The answer could not be completed.');
    }
  },
}, { events: ['text_delta'] });
```

Each frame is an event of the Laravel AI SDK, with its name in `frame.event` (`stream_start`, `text_delta`, `tool_call`, `tool_result`, `stream_end`...) and the same data the SDK broadcasts. List in `events` every name the page handles: the browser's `EventSource` delivers a named event only to a listener for that name. To receive them all without a list, open the stream with the `fetchSource` of `@iq-stream/iq-stream/fetch`. A plain `new EventSource(ticket.url)` works too, with an `addEventListener()` for each name.

That's it: your agent's answers are streaming.

## Good to know

- **A new ticket for every message.** Each answer is a stream of its own, so don't reuse a ticket for the next one.
- **`broadcastNow()` works too**, when you'd rather run the agent in a job or command of your own. Not in the request that returns the ticket, though: the page would get the ticket only once the answer is over. The plain `broadcast()` method, which queues every event separately, isn't supported: use `broadcastOnQueue()` or `broadcastNow()`.
- **When the agent fails**, the page hears it at once: it receives the SDK's `stream_failed` event when `events` lists it, and `onClose` gets an outcome of type `fail`.
- **Leave out the events you don't need** with the SDK's own `#[WithoutBroadcasting(...)]` attribute on the agent, as usual.
- **Browsers reach the server at another address**, such as a public hostname in front of a private one? Set it in `IQ_STREAM_PUBLIC_URL`.
- **To see every setting**, publish the configuration file with `php artisan vendor:publish --tag=iq-stream-config`.

## License

MIT
