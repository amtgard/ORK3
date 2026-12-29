# API v1 reference

This page describes how the original ORK service (v1) behaves on the wire, and lists the v1 methods that still see use or have a v2 replacement. It is a reference for people maintaining an existing client. New work should use [API v2](index.php?Route=ApiDocs); the [migration guide](index.php?Route=ApiDocs/migration) maps every v1 call that consumers make to its v2 route, field by field.

v1 is **deprecated**. It keeps working and its responses are unchanged. No retirement date has been set.

## Entry points

| Surface | Address | Notes |
|---|---|---|
| JSON bridge | `orkservice/Json/index.php?call=Class/Method` | Calls one public method of one of the exposed classes. |
| JSON services | `orkservice/Search/SearchService.php?Action=Search/Player`, and the `Live`, `Weather` and `EraPhoenice` equivalents | Small purpose-built endpoints with their own payloads. |

## Requests to the bridge

The call is `call=Class/Method`. Arguments go in a `request` array, as `request[Field]=value`, using GET or POST (the two are equivalent). Field names are the method's own, in `PascalCase`.

```
GET orkservice/Json/index.php?call=Kingdom/GetKingdomDetails&request[KingdomId]=12
```

- **Authentication.** Most calls that act for a player take the session `Token` as a request field. Non-browser clients also send the `X-Ork-Key` header they were issued, and `X-ORK-Client: <App>/<version>` to identify themselves.
- **Numbers.** The response is encoded with numeric checking: a string made only of digits comes back as a number, so a value such as `007` returns as `7` and a very long digit string loses precision. Treat identifiers as numbers, and keep phone numbers and similar text out of fields that rely on exact text.
- **`Method0` form.** Appending `0` to a method name (`GetPlayer0`) accepts the arguments as top-level fields instead of inside `request`, and requires every field the method reads.
- **Discovery.** `index.php` with no arguments lists the exposed classes; `?list=Class` lists a class's methods; `?describe=Class/Method` describes one method's arguments.

## Responses from the bridge

The HTTP status is `200` for nearly every outcome, including errors. The outcome is in the body, which takes one of these shapes depending on what the method returned:

| Shape | Looks like |
|---|---|
| A plain value | `{"Result": <value>, "Status": true, "Code": 0}` |
| A value with its own status and code | `{"Status": false, "Code": 3, "Result": ...}`, passed through |
| A domain status object | `{"Status": {"Status": 0, "Error": "Success", "Detail": null}, "<Name>": ..., "Code": 0, "Details": "..."}`. `Status.Status` is `0` on success and a non-zero code (for example `5`, not authorized) on failure. |
| A flat status | `{"Status": 5, "Error": "Not authorized.", "Detail": null, "Code": 0, "Details": "..."}` |
| A bridge error | `{"Result": null, "Status": false, "Code": 2, "ClassCode": <n>, "ErrorMessage": "...", "Trace": ...}` |

`Trace` appears when tracing is on. Always check the body, not the HTTP status.

### Bridge error codes

When the bridge itself refuses a call, `Code` is `2` and `ClassCode` says why:

| `ClassCode` | Meaning |
|---|---|
| 0 | Missing or mistyped arguments |
| 1 | The class is not exposed at this endpoint |
| 3 | The class or the method does not exist (this also answers a method that is not callable) |
| 5 | `call` is not of the form `Class/Method` |
| 6 | The method name is not callable over HTTP |
| 7 | The presented `ork_` API key is invalid, revoked, suspended or expired (HTTP 401) |
| 8 | The presented `ork_` API key is over its per-minute rate limit (HTTP 429, with `Retry-After`) |

The two key refusals (7 and 8) also carry `"Success": false` and `"Detail"` with the same message, so a JSON service caller gets its usual error document.

## JSON services

The `Search`, `Live`, `Weather` and `EraPhoenice` endpoints take `Action=Class/Method` and plain query parameters. They answer with the bare payload: a JSON array or object with no envelope. A missing or invalid parameter is reported as a `{"Success": false, "Detail": "..."}` document, which can precede the payload in the same response, so read the whole body. Responses are served with a `text/html` content type.

## Deprecation signals

When the server is configured with a deprecation date, responses carry:

- `Deprecation: @<unix time>`;
- `Link: <.../index.php?Route=ApiDocs/migration>; rel="deprecation"`;
- for a method with a single v2 replacement, `Link: <.../api/v2/...>; rel="successor-version"`; for a method split across several routes, a link to that method's section of the migration guide.

No `Sunset` header is sent, because no retirement date has been set.

## Methods

The list below includes only methods that have recorded traffic or a v2 replacement. Methods without a replacement are not described here. Use the migration guide for the field-level changes of the calls that consumers make.
