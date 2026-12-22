# Changelog

## 0.1.0-RC.12 - 2026-12-22

### Breaking changes

- withMaxItems() moves from Paginator to the new ItemPaginator, which generated clients return for operations that model both items and a page size. Paginator is now extensible.

### Features

- Add ItemPaginator and AbstractClient::createItemPaginator() so withMaxItems() is available only where the operation supports it.

## 0.1.0-RC.11 - 2026-12-21

### Bug fixes

- Match waiter acceptors before the deadline check.
- Add continuous fuzz testing with php-fuzzer. Fuzzing found and fixed leaked InvalidArgumentException from timestamp parsing in the CBOR, JSON and XML deserializers, array and object values for text members in the JSON deserializer, non-scalar map keys in CBOR documents, short date-time values in TimestampFormat, query string handling in SignatureV4, trailing newlines in isValidHostLabel, and bare IPv6 hosts in parseURL.

## 0.1.0-RC.10 - 2026-12-18

### Features

- The dynamic client supports `@streaming` blob members for input and output. `AbstractDocument::asStream()` returns the stream held by a `BlobDocument`.

### Bug fixes

- Keep a no-auth operation unsigned under endpoint auth.

## 0.1.0-RC.9 - 2026-12-12

### Features

- Add a typed RequestOverrideConfig constructor and HttpRequestOverride for per-call HTTP overrides, including clearProxy.
- Prepend the @endpoint trait host prefix to the request host before signing. Set the DisableHostPrefixInjection client context value to turn it off.
