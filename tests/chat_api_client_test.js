'use strict';

const assert = require('node:assert/strict');
const { createJarvisChatClient, JarvisChatRequestError } = require('../assets/js/chat-api-client.js');

function response(status, payload) {
  return {
    ok: status >= 200 && status < 300,
    status,
    text: async () => typeof payload === 'string' ? payload : JSON.stringify(payload)
  };
}

async function rejectsWith(client, status, type = 'http') {
  await assert.rejects(client.send('hello'), (error) => {
    assert.ok(error instanceof JarvisChatRequestError);
    assert.equal(error.type, type);
    assert.equal(error.status, status);
    return true;
  });
}

(async () => {
  let captured;
  const client = createJarvisChatClient({
    endpoint: 'api/chat.php',
    csrfToken: 'test-csrf-token',
    fetchImpl: async (url, options) => {
      captured = { url, options };
      return response(200, { data: { message: { role: 'assistant', content: '<b>safe text</b>' } } });
    }
  });

  assert.equal(await client.send('hello'), '<b>safe text</b>');
  assert.equal(captured.url, 'api/chat.php');
  assert.equal(captured.options.method, 'POST');
  assert.equal(captured.options.credentials, 'same-origin');
  assert.deepEqual(captured.options.headers, {
    'Content-Type': 'application/json',
    'X-CSRF-Token': 'test-csrf-token'
  });
  assert.deepEqual(JSON.parse(captured.options.body), { message: 'hello' });
  assert.deepEqual(Object.keys(JSON.parse(captured.options.body)), ['message']);

  const structuredWithoutPersistence = await client.sendStructured('hello');
  assert.deepEqual(structuredWithoutPersistence, { content: '<b>safe text</b>', conversationId: null });
  assert.deepEqual(JSON.parse(captured.options.body), { message: 'hello' });

  const persistedClient = createJarvisChatClient({
    endpoint: 'api/chat.php',
    csrfToken: 'token',
    fetchImpl: async () => response(200, {
      data: { message: { role: 'assistant', content: 'saved' }, conversation_id: 42 }
    })
  });
  assert.deepEqual(await persistedClient.sendStructured('hello'), { content: 'saved', conversationId: 42 });
  assert.equal(await persistedClient.send('hello'), 'saved');

  for (const invalidId of ['42', 0, -1, 1.5, Number.MAX_SAFE_INTEGER + 1, null]) {
    await rejectsWith(createJarvisChatClient({
      endpoint: 'api/chat.php',
      csrfToken: 'token',
      fetchImpl: async () => response(200, {
        data: { message: { role: 'assistant', content: 'saved' }, conversation_id: invalidId }
      })
    }), 200, 'malformed_response');
  }

  for (const status of [401, 403, 419, 429, 503, 504]) {
    await rejectsWith(createJarvisChatClient({
      endpoint: 'api/chat.php',
      csrfToken: 'token',
      fetchImpl: async () => response(status, { error: { code: 'test' } })
    }), status);
  }

  await rejectsWith(createJarvisChatClient({
    endpoint: 'api/chat.php',
    csrfToken: 'token',
    fetchImpl: async () => response(200, 'not-json')
  }), 200, 'malformed_response');

  await rejectsWith(createJarvisChatClient({
    endpoint: 'api/chat.php',
    csrfToken: 'token',
    fetchImpl: async () => response(200, { data: { message: { role: 'user', content: 'wrong role' } } })
  }), 200, 'malformed_response');

  await assert.rejects(createJarvisChatClient({
    endpoint: 'api/chat.php',
    csrfToken: 'token',
    fetchImpl: async () => { throw new TypeError('offline'); }
  }).send('hello'), (error) => error.type === 'network');

  let attempts = 0;
  const noRetryClient = createJarvisChatClient({
    endpoint: 'api/chat.php',
    csrfToken: 'token',
    fetchImpl: async () => {
      attempts += 1;
      throw new TypeError('offline');
    }
  });
  await assert.rejects(noRetryClient.send('hello'), (error) => error.type === 'network');
  assert.equal(attempts, 1);

  assert.throws(
    () => createJarvisChatClient({ endpoint: '', csrfToken: 'token', fetchImpl: async () => {} }),
    (error) => error.type === 'configuration'
  );

  console.log('chat_api_client_test: 22 checks passed');
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
