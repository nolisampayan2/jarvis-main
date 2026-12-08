# Conversation persistence API contract

This document records the approved contract for the disabled-by-default conversation persistence foundation. It does not enable storage or change the current stateless frontend.

## Feature-flag behavior

- `CHAT_PERSISTENCE_ENABLED=false` remains the default.
- While disabled, chat requests contain exactly `{ "message": "..." }`; a browser-supplied `conversation_id` is rejected.
- Conversation and message endpoints return `feature_unavailable` while disabled.
- Opening New Chat does not create an empty database conversation. When persistence is later enabled, the first successfully generated and atomically saved user/assistant turn creates the conversation.
- Provider failures and failed persistence transactions must not leave a completed conversation turn.

## Response contract

- Database timestamps are stored and read through a PDO connection whose session time zone is fixed to UTC.
- Conversation and message timestamps are exposed as ISO 8601 UTC strings such as `2026-10-20T14:05:06Z`. Nullable timestamps remain JSON `null`.
- Conversation identifiers are positive JSON integers. Missing identifiers remain absent where optional; invalid or unexpected identifiers are rejected rather than coerced.
- List envelopes retain the existing shapes:
  - conversations: `data.conversations` and nullable `data.next_cursor`
  - messages: `data.messages` and nullable integer `data.next_cursor`
  - chat: `data.message`, optional `data.usage`, and, only when persistence is enabled, `data.conversation_id`
- Pagination cursors remain opaque to clients. Timestamp presentation does not alter the database-format timestamp encoded inside an existing conversation cursor.

## Concurrency and duplicate policy

- The current frontend permits one in-flight send and does not retry failed chat requests automatically.
- A future history UI must lock New Chat, conversation switching, rename, and delete controls while a send is pending. This prevents the response from being attributed to a different visible conversation.
- The server rechecks ownership inside the persistence transaction and saves a successful user/assistant turn atomically.
- The API does not currently provide an idempotency key or an exactly-once guarantee. If a client deliberately repeats a completed request, a second turn may be stored. Adding idempotency would require a separately reviewed schema and API change.
- Stale, deleted, or cross-user conversation identifiers are treated as not found.

## Privacy rollout prerequisite

Persistence must not be enabled until the frontend history controls, integrated tests, database migration, and user-facing disclosure are approved. The disclosure draft is in `docs/conversation-persistence-disclosure-draft.md`; it must explain database storage, Groq processing, deletion and backup limitations, infrastructure access, and the absence of automatic administrator access to private conversations.
