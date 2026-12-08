# Conversation persistence disclosure draft

This wording must be reviewed and displayed before `CHAT_PERSISTENCE_ENABLED` is enabled:

> When conversation history is enabled, JARVIS stores your chat messages and AI responses in the JARVIS database so you can return to them later. Your messages are sent to the configured AI provider, Groq, for processing. Saved conversations remain until you delete them or a future documented retention policy applies. Deleting a conversation removes its active records from the JARVIS database, but older copies may remain in infrastructure backups until those backups expire. Hosting and database operators may have infrastructure-level access. Application administrators do not automatically receive access to your private conversations or saved memories.

Recommended placement:

- A concise notice beside the first-send action before history is activated.
- A persistent privacy/storage explanation in About.
- A confirmation dialog before permanent conversation deletion.

Do not describe this processing as end-to-end encrypted, zero-retention, or immediate deletion from backups. The eventual production notice must also reflect Groq's then-current processing terms and the hosting provider's actual backup-retention policy.
