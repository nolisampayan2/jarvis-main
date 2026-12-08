(() => {
  'use strict';

  class JarvisConversationRequestError extends Error {
    constructor(type, status = 0) {
      super(type);
      this.name = 'JarvisConversationRequestError';
      this.type = type;
      this.status = status;
    }
  }

  const isoUtcPattern = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/;
  const opaqueCursorPattern = /^[A-Za-z0-9_-]{1,128}$/;

  function positiveInteger(value) {
    return Number.isSafeInteger(value) && value > 0;
  }

  function nullableTokenCount(value) {
    return value === null || (Number.isSafeInteger(value) && value >= 0);
  }

  function validTimestamp(value, nullable = false) {
    if (nullable && value === null) return true;
    if (typeof value !== 'string' || !isoUtcPattern.test(value)) return false;
    const parsed = new Date(value);
    return !Number.isNaN(parsed.getTime()) && parsed.toISOString().replace('.000Z', 'Z') === value;
  }

  function normalizeConversation(value) {
    if (
      !value || typeof value !== 'object' || Array.isArray(value)
      || !positiveInteger(value.id)
      || typeof value.title !== 'string' || !value.title.trim()
      || value.status !== 'active'
      || !validTimestamp(value.last_message_at, true)
      || !validTimestamp(value.created_at)
      || !validTimestamp(value.updated_at)
    ) {
      throw new JarvisConversationRequestError('malformed_response', 200);
    }
    return {
      id: value.id,
      title: value.title,
      status: value.status,
      lastMessageAt: value.last_message_at,
      createdAt: value.created_at,
      updatedAt: value.updated_at
    };
  }

  function normalizeMessage(value) {
    if (
      !value || typeof value !== 'object' || Array.isArray(value)
      || !positiveInteger(value.id)
      || (value.role !== 'user' && value.role !== 'assistant')
      || typeof value.content !== 'string' || !value.content.trim()
      || (value.model !== null && typeof value.model !== 'string')
      || !nullableTokenCount(value.input_tokens)
      || !nullableTokenCount(value.output_tokens)
      || !validTimestamp(value.created_at)
    ) {
      throw new JarvisConversationRequestError('malformed_response', 200);
    }
    return {
      id: value.id,
      role: value.role,
      content: value.content,
      model: value.model,
      inputTokens: value.input_tokens,
      outputTokens: value.output_tokens,
      createdAt: value.created_at
    };
  }

  function createJarvisConversationClient({ conversationsEndpoint, messagesEndpoint, fetchImpl = window.fetch.bind(window) }) {
    if (!conversationsEndpoint || !messagesEndpoint || typeof fetchImpl !== 'function') {
      throw new JarvisConversationRequestError('configuration');
    }
    const baseHref = typeof window !== 'undefined' ? window.location.href : 'https://localhost/';
    const baseOrigin = new URL(baseHref).origin;
    const configuredEndpoints = [conversationsEndpoint, messagesEndpoint].map((endpoint) => new URL(endpoint, baseHref));
    if (configuredEndpoints.some((endpoint) => endpoint.origin !== baseOrigin)) {
      throw new JarvisConversationRequestError('configuration');
    }

    async function request(endpoint, parameters, signal) {
      const url = new URL(endpoint, baseHref);
      Object.entries(parameters).forEach(([name, value]) => {
        if (value !== null) url.searchParams.set(name, String(value));
      });

      let response;
      try {
        response = await fetchImpl(url.toString(), {
          method: 'GET',
          credentials: 'same-origin',
          headers: { Accept: 'application/json' },
          signal
        });
      } catch (error) {
        if (error && error.name === 'AbortError') throw error;
        throw new JarvisConversationRequestError('network');
      }

      let payload;
      try {
        payload = JSON.parse(await response.text());
      } catch (error) {
        if (!response.ok) throw new JarvisConversationRequestError('http', response.status);
        throw new JarvisConversationRequestError('malformed_response', response.status);
      }
      if (!response.ok) throw new JarvisConversationRequestError('http', response.status);
      if (!payload || typeof payload !== 'object' || Array.isArray(payload) || !payload.data || typeof payload.data !== 'object') {
        throw new JarvisConversationRequestError('malformed_response', response.status);
      }
      return payload.data;
    }

    async function listConversations(cursor = null, limit = 20, signal) {
      if ((cursor !== null && (typeof cursor !== 'string' || !opaqueCursorPattern.test(cursor))) || !positiveInteger(limit) || limit > 50) {
        throw new JarvisConversationRequestError('invalid_request');
      }
      const data = await request(conversationsEndpoint, { cursor, limit }, signal);
      if (!Array.isArray(data.conversations) || (data.next_cursor !== null && (typeof data.next_cursor !== 'string' || !opaqueCursorPattern.test(data.next_cursor)))) {
        throw new JarvisConversationRequestError('malformed_response', 200);
      }
      const conversations = data.conversations.map(normalizeConversation);
      if (new Set(conversations.map((conversation) => conversation.id)).size !== conversations.length) {
        throw new JarvisConversationRequestError('malformed_response', 200);
      }
      return {
        conversations,
        nextCursor: data.next_cursor
      };
    }

    async function loadMessages(conversationId, cursor = null, limit = 50, signal) {
      if (!positiveInteger(conversationId) || (cursor !== null && !positiveInteger(cursor)) || !positiveInteger(limit) || limit > 100) {
        throw new JarvisConversationRequestError('invalid_request');
      }
      const data = await request(messagesEndpoint, { conversation_id: conversationId, cursor, limit }, signal);
      if (!Array.isArray(data.messages) || (data.next_cursor !== null && !positiveInteger(data.next_cursor))) {
        throw new JarvisConversationRequestError('malformed_response', 200);
      }
      const messages = data.messages.map(normalizeMessage);
      if (
        new Set(messages.map((message) => message.id)).size !== messages.length
        || messages.some((message, index) => index > 0 && message.id <= messages[index - 1].id)
      ) {
        throw new JarvisConversationRequestError('malformed_response', 200);
      }
      return {
        messages,
        nextCursor: data.next_cursor
      };
    }

    return { listConversations, loadMessages };
  }

  const api = { createJarvisConversationClient, JarvisConversationRequestError };
  if (typeof window !== 'undefined') window.JarvisConversationApiClient = api;
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
})();
