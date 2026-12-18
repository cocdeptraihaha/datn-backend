# Search operations scripts

Trusted entry point for `.github/workflows/search-operations.yml`. The workflow
only runs after verifying the deployed backend checkout is clean `main` at the
same commit as the workflow run.

| Operation | Effect |
|---|---|
| `status` | Read-only: feature flags, embedding health, vector/table readiness, product coverage, and embeddings queue backlog/failed counts. |
| `prepare` | Verifies prerequisites, installs/enables the managed `datn-queue-embeddings` systemd unit only when safe, sets `SEMANTIC_INDEXING_ENABLED=true` and `SEMANTIC_SEARCH_ENABLED=false`, rebuilds config cache, and restarts only that worker. |
| `pilot` | Queues `search:reindex` for fixed QA tenant `nep-nha-qa17` only, without `--force`. |
| `verify-pilot` | Read-only pilot coverage report plus a synthetic semantic search through the real Laravel services with process-only config overrides; logs only counts/booleans. |
| `batch` | Queues up to 5 remaining tenants per run with a 15-second pause between tenants; skips unchanged products and never uses `--force`. |
| `enable` | Enables serving only after health, full coverage, and zero embeddings backlog/failures; restarts the dedicated worker. |
| `disable` | Sets both flags to `false`, rebuilds config cache, and stops only a verified managed worker. Embedding data is never dropped. |

The managed unit uses `queue:work database --queue=embeddings`, runs as
`www-data`, and is low priority (`Nice=19`, `CPUWeight=50`). Existing unit files
are never overwritten; an unexpected unit or extra embeddings worker aborts the
operation before changes. `.env` updates touch only the two approved flag lines
and preserve all other bytes, permissions, and ownership.
