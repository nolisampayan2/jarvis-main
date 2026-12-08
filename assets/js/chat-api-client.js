(() => {
  'use strict';

  class JarvisChatRequestError extends Error {
    constructor(type, status = 0) {
      super(type);
      this.name = 'JarvisChatRequestError';
      this.type = type;
      this.status = status;
    }
  }

  function createJarvisChatClient({ endpoint, csrfToken, fetchImpl = window.fetch.bind(window) }) {
    if (!endpoint || !csrfToken || typeof fetchImpl !== 'function') {
      throw new JarvisChatRequestError('configuration');
    }

    async function sendStructured(message, signal) {
      let response;
      try {
        response = await fetchImpl(endpoint, {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': csrfToken
          },
          body: JSON.stringify({ message }),
          signal
        });
      } catch (error) {
        if (error && error.name === 'AbortError') throw error;
        throw new JarvisChatRequestError('network');
      }

      let payload;
      try {
        payload = JSON.parse(await response.text());
      } catch (error) {
        if (!response.ok) throw new JarvisChatRequestError('http', response.status);
        throw new JarvisChatRequestError('malformed_response', response.status);
      }

      if (!response.ok) throw new JarvisChatRequestError('http', response.status);

      const assistant = payload && payload.data && payload.data.message;
      if (!assistant || assistant.role !== 'assistant' || typeof assistant.content !== 'string' || !assistant.content.trim()) {
        throw new JarvisChatRequestError('malformed_response', response.status);
      }

      let conversationId = null;
      if (Object.prototype.hasOwnProperty.call(payload.data, 'conversation_id')) {
        conversationId = payload.data.conversation_id;
        if (!Number.isSafeInteger(conversationId) || conversationId <= 0) {
          throw new JarvisChatRequestError('malformed_response', response.status);
        }
      }

      return { content: assistant.content.trim(), conversationId };
    }

    return {
      sendStructured,
      async send(message, signal) {
        const result = await sendStructured(message, signal);
        return result.content;
      }
    };
  }

  const api = { createJarvisChatClient, JarvisChatRequestError };
  if (typeof window !== 'undefined') window.JarvisChatApiClient = api;
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
})();
