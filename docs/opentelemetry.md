# Reading Semantic Logs with OpenTelemetry Vocabulary

This page is a reading aid for people who know OpenTelemetry (OTel). It names the nearest OTel concept for each part of a semantic log and says where the two differ.

## Mapping

| Semantic log | Nearest OTel concept | The difference that matters |
|---|---|---|
| Document (`flush()` result) | A trace, or one batch of log records | One JSON document per `flush()`. It has no `trace_id`; it is complete when `flush()` returns. |
| Record (`type` + `context`) | A span, or a `LogRecord` | A record is one occurrence. Which OTel shape it resembles depends on its kind (rows below). |
| Completed interval (has `close`) | A span | One record holding two observations: `context` at the start, `close.context` at the end. A span is one object with start and end timestamps. |
| Interrupted interval (`log`, no `close`) | A span that was started and never ended | The record states that its end was never observed, and the logger adds a root `semantic_logger_error` point with code `unclosed_at_flush`. |
| Point (no `close`, `log`, `openId`) | A span event, or a `LogRecord` with an `EventName` | A point is a record of its own: in the `log` of the operation open when `event()` runs, or in the document's root `log` when none is open. A span event is attached to its span; the Span API's `AddEvent` is planned for deprecation in favour of log-based events. |
| Nesting (`log` inside a record) | `parent_id` | A child sits in its parent's `log`. A span names its parent by `parent_id`. |
| Order (array position) | Span `start_time` / `end_time` | The sequence is a depth-first walk of the array. A span carries timestamps. |
| Timestamps, duration | `Timestamp`, span start/end | Core records carry no timestamps. With `DevSemanticLogger`, a `close` may carry `profile.wallTime`, a duration. A start time, when needed, is a field of your own context. |
| `SpanKind`, `Status`, exceptions | `SpanKind`, `Status`, `exception.*` | None in the core. A failure is a field of your own context, or a point of your own type. |
| `context` | Attributes | `context` is one typed object whose shape is a JSON Schema per `type`. Attributes are key-value pairs named by semantic conventions. OTel Context, the propagation carrier of the active span, is a different thing. |
| `schemaUrl` | `schema_url` | A record's `schemaUrl` is the JSON Schema of its `context`; each `type` resolves to one. OTel's `schema_url` is set on a resource or scope and identifies a telemetry schema, a versioned file of transformations between versions. |
| Document `links` | Span links | `links` are RFC 8288 `{rel, href, title?, type?}` entries on the document, supplied at `flush()`. A span link holds a `SpanContext` (trace and span ids) and attributes, and can point into another trace. |
| `x-volatile` | No counterpart | An extension keyword on a context property. With `stree --snapshot --schema-dir=<dir>`, the renderer prints its value as `[volatile]`, so that runs of the same operation render the same bytes. |
| Record cap (default 1000) | Span limits (events, links, attributes per span; default 128 each) | The cap counts the opens, events and rejected closes of one document. Past it, these calls are dropped, as is the close of a dropped open, and one `semantic_logger_truncated` point records the limit, the number of dropped calls and the type of the first (`semantic_logger_error` for a rejected close). The close of a recorded open, the diagnostic for a context that cannot be serialized, the `unclosed_at_flush` diagnostic and the truncation point are not counted, so a document can hold more records than the cap. OTel samplers decide which spans are recorded and exported. |
| `id` (`type_N`) | `span_id` | Ids are per-type counters, unique within one document, and optional for readers. They are not random. Every `flush()` restarts the counters, so each document can have its own `request_1`; an id names a record only within its document. |

An orphan close is a root record with `openId` whose open is not in the document, or a duplicate close. OTel has no counterpart, and `SemanticLogger` never writes one.

## Carrying an external trace id

The log has no trace id field, and `context` is open to your own fields. A context can carry the id of a trace that an OTel SDK started:

```php
use Koriym\SemanticLogger\AbstractContext;

final class RequestContext extends AbstractContext
{
    public const TYPE = 'request';
    public const SCHEMA_URL = 'https://example.com/schemas/request.json';

    public function __construct(
        public readonly string $path,
        public readonly string $traceId,
    ) {}
}
```

```json
{
  "type": "object",
  "properties": {
    "path": { "type": "string" },
    "traceId": { "type": "string", "pattern": "^[0-9a-f]{32}$", "x-volatile": true }
  },
  "required": ["path", "traceId"]
}
```

The logger records the id as given in the `request` record's `context`; it does not check the pattern. `SemanticLogValidator` checks it, like any other property, when it validates the document against the schemas in your schema directory. Marked `x-volatile`, it renders as `[volatile]` in snapshot output, so a changing trace id does not change a golden snapshot.

To point from the document to a trace UI, pass a link to `flush()`:

```php
$logger->flush([['rel' => 'related', 'href' => 'https://tracing.example.com/trace/4bf92f35']]);
```

## OTel pages

- [Trace API: Span, SpanContext, Links, Events](https://opentelemetry.io/docs/specs/otel/trace/api/)
- [Traces concepts: parent_id, span_id, trace_id, timestamps](https://opentelemetry.io/docs/concepts/signals/traces/)
- [Logs data model: EventName, TraceId, SpanId](https://opentelemetry.io/docs/specs/otel/logs/data-model/)
- [Deprecating span events (blog)](https://opentelemetry.io/blog/2026/deprecating-span-events/)
- [Telemetry schemas and `schema_url`](https://opentelemetry.io/docs/specs/otel/schemas/)
- [Sampling concepts](https://opentelemetry.io/docs/concepts/sampling/)
- [Trace SDK: samplers, span limits](https://opentelemetry.io/docs/specs/otel/trace/sdk/)
