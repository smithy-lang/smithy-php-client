# Changelog

## 0.1.0-RC.9 - 2026-12-12

### Features

- Add a typed RequestOverrideConfig constructor and HttpRequestOverride for per-call HTTP overrides, including clearProxy.
- Prepend the @endpoint trait host prefix to the request host before signing. Set the DisableHostPrefixInjection client context value to turn it off.
