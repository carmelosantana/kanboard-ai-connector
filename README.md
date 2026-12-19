# AiConnector — Kanboard Plugin

Universal multi-provider AI backend for the Kanboard plugin suite. AiConnector
owns provider configuration, API-key storage, and the [`php-agents`](https://github.com/carmelosantana/php-agents)
library, and exposes a small PHP API (`ProviderRegistry`) that other plugins
consume instead of talking to any AI provider directly. It has no user-facing
feature of its own beyond its Settings page — it exists to be depended on.

## Requirements

- Kanboard >= 1.2.47
- PHP >= 8.4
- An API key for at least one hosted provider, or a reachable Ollama server
  (no key required)

## Installation

1. Copy or clone this directory to `<kanboard-root>/plugins/AiConnector/`.
2. Inside the plugin directory, install PHP dependencies (this vendors
   `php-agents` and its HTTP client — there is no way to skip this step):
   ```
   composer install --no-dev
   ```
3. Set file permissions so the web server can read the plugin:
   ```
   chmod -R o+rX AiConnector/
   ```
4. Go to **Settings → Plugins** in Kanboard to confirm the plugin is active.
5. Go to **Settings → AI Connector** to add a provider profile.

## Provider types

AiConnector supports seven provider types, all over HTTP via `php-agents`:

| Provider type | Label | Default model | Env var fallback |
|---|---|---|---|
| `anthropic` | Anthropic (Claude) | `claude-sonnet-5-5` | `ANTHROPIC_API_KEY` |
| `openai` | OpenAI (Chat Completions) | `gpt-4o` | `OPENAI_API_KEY` |
| `openai_responses` | OpenAI Responses (Codex / gpt-5) | `gpt-5` | `OPENAI_API_KEY` |
| `grok` | Grok (xAI) | `grok-3` | `XAI_API_KEY` |
| `gemini` | Google Gemini | `gemini-2.5-flash` | `GEMINI_API_KEY` |
| `mistral` | Mistral | `mistral-large-latest` | `MISTRAL_API_KEY` |
| `ollama` | Ollama (local, keyless) | `llama3.2` | — (honours `OLLAMA_HOST`) |

Both OpenAI-flavored types share the `OPENAI_API_KEY` env var fallback since
they're the same account/key on OpenAI's side — only the API surface
(Chat Completions vs. Responses) differs.

## Profiles + default

Configuration is organized as named **profiles**: `{id, label, provider,
model, base_url}`. Add, edit, and remove profiles from **Settings → AI
Connector**. Exactly one profile can be marked the **default** — it's the one
`ProviderRegistry::buildProvider()` / `structured()` use when a consumer
doesn't pass an explicit profile id.

Any plugin with two or more profiles configured can offer a point-of-use
provider picker instead of always using the default; see SubtaskGenerator's
Generate-subtasks modal for an example.

## Key storage

- API keys are stored **separately** from the profiles list, under
  `aiconnector_key_<profile-id>` in Kanboard's `settings` table — never
  embedded in the profiles JSON itself.
- The key field in the settings form always renders masked (`••••••••`) and
  is never echoed back into the HTML response. Submitting the form with the
  placeholder unchanged, or leaving the field blank, preserves the existing
  stored key.
- Keys are never written to the PHP error log. On a provider failure, only
  the exception class and code are logged — never the exception message,
  request URL, or provider response body.
- As a fallback, when a profile's stored key is empty, AiConnector resolves
  the provider type's env var (see the table above). Ollama is keyless and
  ignores both — it instead honours `OLLAMA_HOST` for the server address (see
  below).
- Ollama base URL resolution order: profile `base_url` override →
  `OLLAMA_HOST` (with `/v1` appended) → `http://localhost:11434/v1`.

## Network security (SSRF guard)

Profiles that call a base URL (OpenAI-compatible, OpenAI Responses, Ollama) are
checked when saved and again before every request, after DNS resolution:

- **Allowed hosts** (Settings → AI Connector → Network Security): one host or IP
  per line, `*.example.com` for subdomains. Empty allows any public host.
- **Private networks** — RFC 1918, loopback, CGNAT (`100.64.0.0/10`), IPv6 `::1`
  and `fc00::/7` — are refused unless **Allow providers on private networks** is
  ticked. A local Ollama (including the `localhost` default and `OLLAMA_HOST`)
  needs it.
- **Always refused**: link-local and cloud metadata (`169.254.0.0/16`, incl.
  `169.254.169.254`; `fe80::/10`; `fd00:ec2::254`; `100.100.100.200`), multicast,
  reserved ranges, IPv4-mapped / NAT64 / 6to4 forms of those, and numeric
  shorthand hosts such as `2130706433`.
- **NAT64**: an address under `64:ff9b::/96` or the local-use `64:ff9b:1::/48` is
  also judged by the IPv4 address it carries. If your network runs NAT64 on its
  own prefix, list it under **NAT64 prefixes** (lengths 32, 40, 48, 56, 64 or 96);
  listing a prefix inside `64:ff9b:1::/48` sets its layout. A listed prefix can
  only tighten the check, never loosen it. An IP-literal host under a NAT64
  prefix matches the allowed hosts through its IPv4 address.
- The HTTP client is pinned to the checked address and does not follow redirects.

Anthropic, Grok, Gemini and Mistral call fixed vendor hosts and ignore the base URL.

## AI limits

**Settings → AI Connector → AI Limits** caps what anyone can spend through the
plugins that use AI Connector:

- **AI requests per person per hour** (default 30) — one quota shared by all of a
  person's AI features, over a sliding hour.
- **Longest AI request (characters)** (default 32,000) — the text a plugin sends,
  system prompt and response schema included.

![The AI Limits section of the AI Connector settings](https://raw.githubusercontent.com/carmelosantana/kanboard-ai-connector/main/docs/screenshots/ai-limits.webp)

- **AI requests running at once per person** (default 3, ceiling 20) — how many
  streamed requests one person can have open at the same time (v1.5.0). It bounds the
  PHP workers and provider connections a person can hold; the hourly limit bounds spend.

None of the limits can be switched off: the hourly limit goes up to 10,000, the
length cap up to 1,000,000 characters and the concurrent limit up to 20. Test Connection counts against the
admin's own hourly limit. A request past either limit is refused before
it reaches the provider, and the person sees why. A person's requests are checked and
counted one at a time, so parallel requests cannot overshoot the quota.

Plugins that ask for AI Connector 1.3.0 or later use these limits, and keep their
AI features off with an older AI Connector.

## Model routing

AI Connector decides which profile each AI request uses. The most specific choice wins:

1. **A person's pick**, where a plugin shows the AI model picker.
2. **The project's profile**, set on the project's **AI** page by a project manager.
3. **The feature's assignment** and then **the plugin's assignment**, set by an admin.
4. **The global default** profile.

A locked feature skips 1 and 2 and always uses its assignment. A deleted profile,
or one without a key, is skipped (and logged), and the next level is used. A
project profile an admin no longer makes available is skipped too.

**Settings → AI Connector → Model routing** (admins):

- **Available to users**: which profiles people and project managers may choose.
  The global default is always offered.
- A profile per plugin and per AI feature. Plugins list their features here once installed.
- **Lock**: the feature always uses its assignment and shows no picker.

![The Model routing section of the AI Connector settings](https://raw.githubusercontent.com/carmelosantana/kanboard-ai-connector/main/docs/screenshots/model-routing.webp)

**Project → AI** (project managers): one **AI profile for this project**, and
**Let members switch the AI model**. With the switch off, members see no picker.

![The AI page in a project's settings](https://raw.githubusercontent.com/carmelosantana/kanboard-ai-connector/main/docs/screenshots/project-ai.webp)

Without a project (a personal dashboard, a report across projects), the picker is
shown whenever two or more profiles are available to users and the feature is not locked.

## Test Connection

Each profile row on the Settings page has a **Test Connection** button
(admin-only) that fires a live request through the configured provider and
reports success/failure inline, without leaving the page. It's wired via the
external, CSP-safe `Assets/js/ai-connector.js` — no inline `<script>` blocks.

## MCP tools

With McpServer 0.7.0 or later, agents signed in as an app admin get three tools on `/mcp/admin`:

| Tool | Actions | Notes |
|---|---|---|
| `aiconnector_profiles` | `list`, `routing` | Reads the setup. Read-only tokens may call it. |
| `aiconnector_check` | `models`, `test` | Contacts the provider. `test` is a real AI request: it counts against the caller's hourly AI limit and stops after 45 seconds. |
| `aiconnector_manage` | `create`, `update`, `set_default`, `assign_model` | `set_default` and `assign_model` refuse a profile that has no key. |

- No tool accepts or returns an API key. `create` returns the settings page where a person enters it.
- No tool accepts a server address. `create` can reuse the address of an existing profile of the
  same provider with `server_from`. It refuses when the new profile would send the server's
  environment key to an address that uses its own stored key.
- Deleting profiles, network rules, AI limits, feature locks and "Available to users" stay on the
  settings page.
- Model names come from the provider. Treat them as untrusted text.

Without McpServer, nothing changes.

## The `ProviderRegistry` API (for plugin authors)

Other plugins consume AiConnector by instantiating `ProviderRegistry`
directly — there's no service-container alias to look up:

```php
use Kanboard\Plugin\AiConnector\Model\ProviderRegistry;

$registry = new ProviderRegistry($this->container);
```

Message shape used throughout — a plain array of role/content pairs, no
php-agents types involved:

```php
$messages = [
    ['role' => 'system',    'content' => 'You are a helpful assistant.'],
    ['role' => 'user',      'content' => 'Summarize this task.'],
    ['role' => 'assistant', 'content' => '...'], // optional, prior turns
];
```

Public methods:

- `listProfiles(): array` — `{id, label, provider, model}` per profile (no
  key, no base_url) for populating a dropdown.
- `getDefaultProfileId(): string` — the configured default's id, or `''`
  when none is set or it's dangling.
- `isReady(): bool` — true when at least one profile has a resolvable key
  (stored or env) or is keyless (Ollama). No network call — safe to use for
  gating whether to show an "AI" feature at all.
- `buildProvider(?string $profileId = null): ProviderInterface` — builds a
  configured `php-agents` provider instance for the given profile id (or the
  default). Throws `\RuntimeException` on a missing/unknown profile or
  unsupported provider type; the message never contains a key.
- `structured(array $messages, string $schema, ?string $profileId = null): array`
  — the one call most consumers need. Maps `$messages` to `php-agents`
  message objects, invokes the provider's `structured()`, and normalizes
  **both** of `php-agents`' return shapes (a decoded array for
  Anthropic/OpenAI-Responses tool-use, or a `Response` object with a JSON
  `->content` string for OpenAI/Grok/Gemini/Mistral/Ollama) to a single
  decoded PHP array. Consumers never see or import a
  `CarmeloSantana\PHPAgents\*` class. Since 1.10.1 it applies `AiStream`'s limits:
  the response download is capped at 1 MiB (a larger body fails in transport, before
  anything is decoded) and the document at 256 KiB; an oversized document returns `[]`,
  as invalid output does, and is logged as `output_too_large`.

### Minimal example

```php
use Kanboard\Plugin\AiConnector\Model\ProviderRegistry;

$registry = new ProviderRegistry($this->container);

if (! $registry->isReady()) {
    // no profile configured / no key resolvable — hide the AI feature
    return;
}

$result = $registry->structured(
    messages: [
        ['role' => 'user', 'content' => 'Return 3 short todo titles for: ship the release'],
    ],
    schema: $mySchemaJson, // provider-specific JSON schema string
    // profileId: null uses the default; pass an explicit id for a point-of-use picker
);

// $result is a decoded PHP array — use it directly.
```

## The `AiQuota` API (v1.3.0+)

Call it before every provider request, with the signed-in user's id, a feature
name and the text you will send. `null` means go ahead (the request is counted);
a string is the refusal to show the user.

```php
use Kanboard\Plugin\AiConnector\Model\AiQuota;

$refusal = (new AiQuota($this->container))->consume(
    $this->userSession->getId(),
    'myplugin.summarize',                       // shown in the log on refusal
    array_column($messages, 'content'),         // string or list of strings
);
if ($refusal !== null) {
    $this->response->json(['error' => $refusal], 429);
    return;
}
```

Call it outside any database transaction (it throws inside one, since a rollback
would erase the count). Feature-detect it (`class_exists(AiQuota::class)`) and keep AI off when it is
missing, so an older AI Connector does not leave your feature unmetered.
`maxInputChars()` gives the cap, for trimming optional context to fit.

## Routing API (v1.4.0+)

Register your AI features in `initialize()`. Ids are the names you pass to `AiQuota::consume()`
and match `^[a-z0-9][a-z0-9._-]{0,63}$`:

```php
$this->hook->on('aiconnector:features', fn () => [
    ['id' => 'myplugin.summary', 'label' => t('My plugin: summary'), 'plugin' => 'MyPlugin'],
]);
```

Before each request, resolve the profile and pass it on:

```php
$registry = new ProviderRegistry($this->container);
$profileId = $registry->resolve('myplugin.summary', $projectId, $this->request->getStringParam('ai_profile') ?: null);
$result = $registry->structured($messages, $schema, $profileId);
```

`resolve()` returns `''` when no level has a ready profile. Pass `null` for `$projectId` when the
request has no single project. Never use the posted `ai_profile` directly: `resolve()` ignores a
pick the person may not make.

Show the shared picker in your form with options computed by your controller:

```php
// controller
'ai_options' => $registry->pickerOptions('myplugin.summary', $projectId),
// template
<?= $this->render('AiConnector:picker/select', ['options' => $ai_options]) ?>
```

It renders nothing when the feature is locked, fewer than two profiles are offered, or the
project does not let members switch. Feature-detect with
`method_exists(ProviderRegistry::class, 'resolve')` and keep AI off without it.

## Streaming API (AiStream) (v1.5.0+)

`AiStream` gives a plugin one guarded stream of events for an AI request. It is
UI-agnostic and has no transport: the host decides whether the events go to a page,
server-sent events or a background job. It runs the guard rails (readiness, signed-in
user, registered feature, model routing, the quota and the attempt key) and charges the
request itself, so a host must not also call `AiQuota::consume()`. No `php-agents`
class appears in any request or event.

```php
use Kanboard\Plugin\AiConnector\Stream\AiRequest;
use Kanboard\Plugin\AiConnector\Stream\AiStream;
use Kanboard\Plugin\AiConnector\Stream\Event;

$request = new AiRequest(
    feature: 'myplugin.summary',          // registered on aiconnector:features
    attemptKey: $this->request->getStringParam('attempt'), // one per user action
    messages: $messages,
    schema: $mySchemaJson,                // a structured request; omit for a text stream
    projectId: $projectId,
);

foreach ((new AiStream($this->container))->events($request) as $event) {
    if ($event instanceof Event\StructuredDelta) {
        // a fragment of the JSON document: show progress, never parse it as final
    } elseif ($event instanceof Event\Refused) {
        // nothing was sent: show $event->message
    } elseif ($event instanceof Event\Error) {
        // the attempt was charged and failed: show $event->message
    } elseif ($event instanceof Event\Finish) {
        // $event->result is the decoded array when the reason is "stop", else null;
        // run it through your own normalizer and schema checks as before
    }
}
```

A text stream (no `schema`) sends `Event\TextDelta` (`$event->text`, output-encoded before
display) instead of `StructuredDelta`, and its `Finish` has no `result`.

Feature-detect with `class_exists(AiStream::class)` and keep streaming off without it.
`events()` never throws for what a request or a provider does; it throws
`InvalidArgumentException` only for programmer errors (malformed messages or attempt key,
schema text that is not JSON), and `LogicException` inside a database transaction.
`AiRequest` takes no user id: the signed-in user is read from the session when `events()` is
called, not when the generator is first iterated. `idleTimeout` (default 60 s, clamped to 1-120)
and `maxDuration` (default 300 s, clamped to 1-600) bound a request. A stream ends with
`Error(timeout)` once `maxDuration` has passed, measured from the reservation, including the time
the consumer spends between events. Pass an `AiCancellation` (`isCancelled(): bool`) to let the
person stop it.

### Events

All are `final readonly` classes under `Stream\Event\`.

| Event | Fields | When |
|---|---|---|
| `Started` | `model`, `streaming` | the attempt is reserved and the request is about to go; `streaming` is false on the blocking path |
| `TextDelta` | `text` | answer text (text stream) |
| `StructuredDelta` | `json` | a fragment of the JSON document (structured stream) |
| `ReasoningDelta` | `text` | provider reasoning, where the provider sends it |
| `ToolCallStart` | `index`, `id`, `name` | the model opens a tool call (text stream) |
| `ToolCallEnd` | `index`, `id`, `name`, `arguments` | the call's arguments are complete and decoded |
| `Progress` | `elapsedMs`, `receivedChars` | at most once a second while the stream is idle or flowing; the host's heartbeat |
| `Finish` | `reason`, `model`, `usage`, `result` | terminal: the provider answered. `result` only on a structured stream that ended `stop` and decoded to a non-empty array (an empty `{}` or `[]` is `invalid_output`) |
| `Refused` | `code`, `message` | terminal: no provider request was made and nothing was charged; `quota` and `too_long` are logged, not counted |
| `Error` | `code`, `message` | terminal: the attempt was charged and failed |

A host that drains the generator gets exactly one terminal event, last. `Finish.model` is
the profile's configured model; `usage` is `{promptTokens, completionTokens, totalTokens}`
or null. `message` is a fixed translated sentence; real errors go to the log only.

### Terminal mapping

| Situation | Terminal event |
|---|---|
| No ready profile at all | `Refused(not_ready)` |
| No signed-in user | `Refused(not_signed_in)` |
| Feature not registered on `aiconnector:features` | `Refused(unknown_feature)` |
| Routing finds no ready profile | `Refused(no_profile)` |
| The provider cannot be built (unknown type, unsafe URL) | `Refused(setup_failed)` |
| Input over the length cap | `Refused(too_long)` |
| Same key already used by this user for this feature | `Refused(duplicate_attempt)` |
| Concurrent limit reached | `Refused(too_many_running)` |
| Hourly quota reached | `Refused(quota)` |
| The count could not be stored, or a database or settings failure before any provider call | `Refused(unavailable)` (nothing charged) |
| Cancelled before the reservation | `Refused(cancelled)` (nothing charged) |
| Cancelled after the reservation, before the request | `Finish(cancelled)` (charged) |
| Provider finished: stop, tool use, max tokens, refusal, content filter, context window exceeded | `Finish(stop / tool_use / max_tokens / refusal / content_filter / context_window_exceeded)` |
| Provider paused the turn | `Finish(incomplete)` |
| Provider error, premature end of stream, tool-call overflow | `Error(provider_error)` |
| Idle limit passed, or `maxDuration` passed since the reservation (consumer time between events included) | `Error(timeout)` |
| Transport or HTTP failure, anything else | `Error(provider_error)` |
| The stream ends with no finish | `Error(provider_error)` |
| Cancelled before a finish arrives, including while the host holds an event | `Finish(cancelled)` |
| Finish already received, then cancelled | the provider's `Finish` stands |
| Structured: `stop`, but the document does not decode to a non-empty array | `Finish(invalid_output)` |
| Structured: the document is too deep to decode | `Finish(invalid_output)` |
| Structured: the document is over the size cap | `Finish(output_too_large)` |

### Host checklist

Before building an `AiRequest`, the host:

- checks CSRF and that the person may use this feature on this project, task or resource (project
  membership, task visibility); AiConnector's routing reads the project's settings but authorizes
  nothing;
- generates the attempt key per user action, server-side or from a client nonce it validates;
- owns cancellation: only the person who started an attempt may stop it;
- runs long requests with `session_write_close()` and `ignore_user_abort(true)`, as AgentChat does;
- treats every delta, reasoning, tool argument and result as untrusted output;
- persists results if it wants to answer duplicates or recover lost answers;
- replaces its own `AiQuota::consume()` call: `AiStream` charges, so a host must not charge again.

### Notes

- The attempt key is required and is the host's idempotency key for one action (1-64 characters of
  `A-Za-z0-9._-`). The same key again is refused as `duplicate_attempt` whether the first attempt is
  running or done, and is never charged. AiConnector stores no output, so it cannot replay one.
  Regenerate is a new key and a new charge, always an explicit action by the person.
- The blocking path is one blocking `chat()` or `structured()` call: the whole answer as one
  `TextDelta` or `StructuredDelta`, tool calls as Start/End pairs, then the terminal event. It
  sends no `Progress`, and cancellation is checked only before the call. A request takes it in
  three cases:
  - **Providers without native streaming** (not a php-agents `AbstractProvider`, e.g. php-agents' CLI
    provider): `Started(streaming: false)`.
  - **Structured requests to a provider without structured streaming** (one that does not
    implement php-agents' `StructuredStreaming`): `Started(streaming: false)`. Every HTTP provider
    AiConnector builds streams structured output since 1.6.0 (php-agents 0.21).
  - **Rejected-stream fallback:** when the streamed request is rejected as a request-shape error
    (HTTP 400, 404, 405, 415 or 422) before any output, AiConnector makes one blocking call on the
    same attempt and the same charge, and logs it. Not on 401/403/429/5xx, not after output, not
    after a cancel. A structured stream falls back to one blocking `structured()` call the same
    way. The consumer keeps the original `Started(streaming: true)`; no second `Started` is sent.

  A structured answer the provider did not finish `stop` ends with the same terminal as a stream
  would (`max_tokens`, `refusal`, `Error(provider_error)`, ...), with no `StructuredDelta` and no
  `result`.
- The deadline is the reservation time plus `maxDuration`. Every provider call is limited to the
  time left before it (a stream's idle limit is `idleTimeout` or the time left, whichever is less; a
  blocking call's idle and total limits are both the time left), and a call that would start after
  the deadline is not made: `Error(timeout)`. AiStream also checks the deadline on every upstream
  event, ticks included, and stops reading with `Error(timeout)`, so a consumer that holds the
  generator between events spends its own request's time. Each time the host resumes the
  generator, the cancel and the deadline are checked again before a `Progress` or the next
  upstream read. A provider `Finish` read before the deadline stands. Providers that are not an `AbstractProvider` (e.g. php-agents' CLI provider) get
  no request limits from AiConnector, only the before-the-call check.
- A streamed structured answer (1.6.0+) is `Started(streaming: true)`, the document's fragments as
  `StructuredDelta` (show them as untrusted progress, never apply them), `Progress` heartbeats, then
  a `Finish` whose `result` is the whole document decoded, under the same 256 KiB and 64-level
  rules. The byte cap is checked before each fragment is shown: the fragment that would cross it
  is dropped, reading stops, and the stream ends `Finish(output_too_large)`. Fragments shown
  before a `refusal`, `max_tokens` or other non-`stop` finish are not a result. A document that
  does not decode (malformed JSON, over 64 levels, a scalar or empty) ends
  `Finish(invalid_output)` with no result, on every provider (OpenAI Responses since 1.10.0,
  php-agents 0.22; before, it ended `Error(provider_error)` there).
- An HTTP error's status is read and its response cancelled: AiConnector never reads an error
  body (php-agents 0.21 throws a status-only exception for streamed errors).
- A blocking structured call downloads at most 1 MiB of response; a larger body fails in transport
  (`Error(provider_error)`) before anything is decoded. The document itself is capped at 256 KiB.
- The attempt is closed (`finished` on any `Finish`, `failed` on an `Error`) before the terminal
  event reaches the host, so keeping the generator afterwards holds no concurrency slot. A
  generator abandoned before its terminal closes the attempt `failed` when it is released.
- A blocking structured answer of `{}` or `[]` is `Finish(invalid_output)`: consumers want a
  document. The 256 KiB cap is measured on the JSON AiConnector re-encodes and emits.
- A `ToolCallStart` without a matching `ToolCallEnd` means the call was not completed (it was
  dropped for an invalid name or id).
- Requires the PHP `mbstring` extension (php-agents needs it, and so does Kanboard).

## Usage events (v1.7.0+)

Each physical provider request dispatches one `aiconnector.usage` Kanboard event
(`ProviderRegistry::USAGE_EVENT`). Its payload is numeric metadata and attribution only:
`profile_id`, `provider_type`, `base_url` (origin only), `requested_model`, `model`,
`operation`, `feature`, `request_id`, `response_id`, `duration_ms`, `failed`, the token counts
`input`, `cache_read`, `cache_write`, `output` and `reasoning`, `usage_complete`, `plugin`,
`user_id`, `project_id`, `task_id`, `run_id` and `context`. Prompt and response text never
appear in it.

Attribute your calls with `withAttribution()`, which returns a copy of the registry:

```php
$registry = new ProviderRegistry($this->container);
if (method_exists($registry, 'withAttribution')) { // AiConnector 1.7.0+
    $registry = $registry->withAttribution(['feature' => 'myplugin.summary', 'project_id' => $projectId]);
}
$result = $registry->structured($messages, $schema);
```

All keys are optional. `plugin` is used only when `feature` is not a registered feature;
`user_id` defaults to the session user; `context` (category => estimated tokens, at most 16
short lowercase names, up to 10,000,000 tokens each) goes on the first request only. A usage
listener that cannot be built or attached, or an event that fails to dispatch, is logged by
exception class and never fails the AI call. `AiStream` attributes its streams by itself.

The provider's own strings are held to identifier shapes: `model` and `requested_model` (up to
191 characters) become `''`, and `request_id` and `response_id` (up to 128) become `null`, when
they carry anything else, such as spaces or control characters; `operation` is one of `chat`,
`stream`, `structured`, `structured_stream`, else `other`.

Attribution is the calling plugin's claim, checked for shape only. Plugins run inside Kanboard
with its full access, so a subscriber may report and total these values but should not grant
access or take security decisions on them.

## ModelCatalog API (v1.1.0+)

Discover a model's context window and estimate token counts. Construct it like
`ProviderRegistry`:

```php
use Kanboard\Plugin\AiConnector\Model\ModelCatalog;

$catalog = new ModelCatalog($this->container);

$max    = $catalog->getContextWindow($profileId);          // int, e.g. 131072
$tokens = $catalog->countTokens($text, $profileId);        // heuristic int estimate
$budget = $catalog->getInputBudget($profileId);            // fits-in-prompt int (reserves 1024 output)
$budget = $catalog->getInputBudget($profileId, 2048);      // custom output reserve
```

- `$profileId` is optional everywhere; `null` uses the default profile.
- **These three methods are non-throwing.** An unknown/missing profile, an
  unreachable Ollama, or an unknown model id falls back to a conservative value.
- **Context resolution:** for Ollama profiles a live `/api/show` lookup runs and
  is cached for 24h; all providers fall back to a curated table
  (`ModelContextTable`, `LAST_VERIFIED` dated) and finally a 8192 default.
- **Token counting** is heuristic (no network, no tiktoken dependency): ~4
  chars/token (3.5 for Anthropic).

- **`listModels($profileId)`** (v1.11.0+) asks the provider which models it offers and returns
  `{source, models: [{id, name, context_window}]}`. It sends a live request, so call it only when a
  person or an agent asks. It throws `UnsafeUrlException` when the network rules refuse the server.

Typical "fit the prompt" loop:

```php
$budget = $catalog->getInputBudget($profileId);
while ($catalog->countTokens($draft, $profileId) > $budget) {
    $draft = shrink($draft);
}
```

Consumers should treat AiConnector as an optional (`recommends`) dependency and
guard usage with `class_exists(ModelCatalog::class)`.

## php-agents load-order rule

AiConnector is the **only** plugin in this suite that bundles `php-agents`
(vendored under `vendor/`). Kanboard gives no guarantee about plugin
`initialize()` call order, so:

- AiConnector's own `initialize()` loads `vendor/autoload.php` but never
  references a `CarmeloSantana\PHPAgents\*` class at init time.
- Consumer plugins (e.g. SubtaskGenerator) must **never** reference a
  `CarmeloSantana\PHPAgents\*` class, and should avoid triggering autoload of
  one, during their own `initialize()`. Only call into `ProviderRegistry`
  methods that touch `php-agents` (`buildProvider()` / `structured()`) at
  request-handling time — inside a controller action, not plugin bootstrap.
  `listProfiles()`, `getDefaultProfileId()`, and `isReady()` are safe at any
  time since they touch no `php-agents` class.

## License

MIT — see [LICENSE](LICENSE).
