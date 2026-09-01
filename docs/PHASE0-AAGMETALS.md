# Phase 0 — AAG Metals live discovery

Observed on **2026-09-01** for `https://aagmetals.com`.

## Runtime

- WordPress: **7.1**
- PHP: **8.2.33**
- Elementor: **4.2.3**
- Elementor Pro: **4.2.2**
- HTTPS: enabled
- WordPress REST API: reachable
- Abilities API namespace: `wp-abilities/v1`
- WordPress Application Password authorization endpoint: advertised by REST API

## MCP state before Phase 1 deployment

Real HTTP `initialize` probes returned `404 rest_no_route` for both:

```text
/wp-json/mcp/mcp-adapter-default-server
/wp-json/wp-control-mcp/mcp
```

The REST index did not expose `mcp`, `wp-control-mcp`, or `wp-control/v1` namespaces.

This proves that no usable MCP HTTP route was active at discovery time. It does not, by itself, distinguish an uninstalled plugin from an installed-but-inactive plugin; an authenticated plugin inventory is still required for that distinction.

## Cloudflare

The `aagmetals.com` zone is active in Cloudflare. No WordPress/MCP compatibility Worker was found in the owning account during discovery.

Per the project architecture, no Cloudflare proxy should be added until the direct WordPress MCP endpoint is deployed and tested.

## Deployment gate

Phase 1 cannot be called complete until:

1. `mcp-adapter` is installed and active.
2. Grenada WP Control Phase 1 is installed and active.
3. A dedicated WordPress service user + Application Password is available.
4. `tests/mcp-smoke.sh` passes `initialize`, `tools/list`, and a real `tools/call`.
