# Frontend streaming protocol

`MacroLLM\Frontend\UiMessageStream` converts an `iterable<StreamChunk>` — from `MacroLLM::stream()` or
`Agent::stream()` — into the [Vercel AI SDK UI message stream
protocol](https://ai-sdk.dev/docs/ai-sdk-ui/stream-protocol): the format `useChat` (React/Vue/Svelte)
consumes natively, with no app-specific SSE parser needed.

## Parts emitted

`start` once, `start-step`/`finish-step` around each model turn, `text-start`/`text-delta`/`text-end`
around a text block, `tool-input-start`/`tool-input-delta`/`tool-input-available` while a tool call's
arguments stream in, `tool-output-available` once `Agent::stream()` has executed the tool, and a final
`finish` part carrying `finishReason` and `messageMetadata` (`usage`, `cost`, `provider`). An exception
raised while iterating produces an `error` part instead, then `data: [DONE]`.

Reasoning parts (`reasoning-start`/`reasoning-delta`/`reasoning-end`) are not emitted yet — no provider
reasoning text reaches `StreamChunk` today.

## Error text is generic by default

`errorText` defaults to `"An error occurred."` — never the raw exception message — because a provider
or internal exception can carry details (hostnames, API error bodies, stack-adjacent text) a browser
should not see. Pass `exposeErrorMessage: true` to any factory method only when the caller has already
decided the raw message is safe to show (e.g. a trusted internal tool).

## Usage

```php
use MacroLLM\Frontend\UiMessageStream;

// Plain streaming chat
$response = UiMessageStream::fromStream($llm, $request)->toResponse();

// An agent's tool loop, streamed
$response = UiMessageStream::fromAgent($agent, 'What is the weather in Bogota?')->toResponse();
```

`toResponse()` returns a ready PSR-7 `ResponseInterface` with `Content-Type: text/event-stream`,
`Cache-Control: no-cache`, `Connection: keep-alive`, `x-vercel-ai-ui-message-stream: v1`, and
`X-Accel-Buffering: no` (disables nginx response buffering, which would otherwise defeat streaming).
The body is a `GeneratorStream`: bytes are pulled from the underlying chunk generator lazily, as the
PSR-7 emitter reads them — nothing is buffered in memory ahead of time.

### Slim 4

```php
$app->post('/chat', function ($request, $response) use ($llm) {
    $body = json_decode((string) $request->getBody(), true);
    $internalRequest = new InternalRequest(messages: [InternalMessage::user($body['message'])]);

    return UiMessageStream::fromStream($llm, $internalRequest)->toResponse();
});
```

### Laravel

```php
Route::post('/chat', function (Request $request) use ($llm) {
    $internalRequest = new InternalRequest(messages: [InternalMessage::user($request->input('message'))]);

    return UiMessageStream::fromStream($llm, $internalRequest)->toResponse();
});
```

### Plain PHP, no PSR-7 emitter

```php
header('Content-Type: text/event-stream');
header('Cache-Control: no-cache');
header('Connection: keep-alive');
header('x-vercel-ai-ui-message-stream: v1');
header('X-Accel-Buffering: no');

UiMessageStream::fromStream($llm, $internalRequest)->emit();
```

### React client (`useChat`)

```tsx
import { useChat } from '@ai-sdk/react';

function Chat() {
  const { messages, sendMessage } = useChat({
    transport: new DefaultChatTransport({ api: '/chat' }),
  });

  return (
    <div>
      {messages.map((m) => (
        <div key={m.id}>{m.parts.map((p) => (p.type === 'text' ? p.text : null))}</div>
      ))}
      <button onClick={() => sendMessage({ text: 'Hello' })}>Send</button>
    </div>
  );
}
```

`useChat` reads the response headers and parts above with no custom parsing code.
