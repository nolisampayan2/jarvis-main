'use strict';

const assert = require('node:assert/strict');
const {
  createJarvisConversationClient,
  JarvisConversationRequestError
} = require('../assets/js/conversation-api-client.js');

function response(status, payload) {
  return {
    ok: status >= 200 && status < 300,
    status,
    text: async () => typeof payload === 'string' ? payload : JSON.stringify(payload)
  };
}

const conversation = {
  id: 7,
  title: '<img src=x onerror=alert(1)> Project',
  status: 'active',
  last_message_at: '2026-10-20T10:00:00Z',
  created_at: '2026-10-20T09:00:00Z',
  updated_at: '2026-10-20T10:00:00Z'
};

const message = {
  id: 11,
  role: 'assistant',
  content: '**Safe** <script>alert(1)</script>',
  model: 'test-model',
  input_tokens: 2,
  output_tokens: 3,
  created_at: '2026-10-20T10:00:00Z'
};

function clientWith(fetchImpl) {
  return createJarvisConversationClient({
    conversationsEndpoint: '/JARVIS/api/conversations.php',
    messagesEndpoint: '/JARVIS/api/messages.php',
    fetchImpl
  });
}

async function expectError(promise, type, status = 0) {
  await assert.rejects(promise, (error) => {
    assert.ok(error instanceof JarvisConversationRequestError);
    assert.equal(error.type, type);
    assert.equal(error.status, status);
    return true;
  });
}

(async () => {
  let captured;
  const listClient = clientWith(async (url, options) => {
    captured = { url, options };
    return response(200, { data: { conversations: [conversation], next_cursor: 'next_1' } });
  });
  const list = await listClient.listConversations(null, 20);
  assert.equal(list.conversations[0].title, conversation.title);
  assert.equal(list.nextCursor, 'next_1');
  assert.match(captured.url, /api\/conversations\.php\?limit=20$/);
  assert.deepEqual(captured.options, {
    method: 'GET', credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: undefined
  });

  const empty = await clientWith(async () => response(200, {
    data: { conversations: [], next_cursor: null }
  })).listConversations();
  assert.deepEqual(empty, { conversations: [], nextCursor: null });

  let paginationUrl = '';
  await clientWith(async (url) => {
    paginationUrl = url;
    return response(200, { data: { conversations: [], next_cursor: null } });
  }).listConversations('cursor_2', 10);
  assert.match(paginationUrl, /cursor=cursor_2/);
  assert.match(paginationUrl, /limit=10/);

  const loaded = await clientWith(async () => response(200, {
    data: { messages: [message], next_cursor: 9 }
  })).loadMessages(7, null, 50);
  assert.equal(loaded.messages[0].role, 'assistant');
  assert.equal(loaded.messages[0].content, message.content);
  assert.equal(loaded.nextCursor, 9);

  let olderUrl = '';
  await clientWith(async (url) => {
    olderUrl = url;
    return response(200, { data: { messages: [], next_cursor: null } });
  }).loadMessages(7, 9, 25);
  assert.match(olderUrl, /conversation_id=7/);
  assert.match(olderUrl, /cursor=9/);
  assert.match(olderUrl, /limit=25/);

  for (const status of [401, 404, 419, 429, 503]) {
    await expectError(clientWith(async () => response(status, { error: { code: 'safe' } })).listConversations(), 'http', status);
  }

  await expectError(clientWith(async () => response(200, 'not-json')).listConversations(), 'malformed_response', 200);
  await expectError(clientWith(async () => response(200, { data: { conversations: [{}], next_cursor: null } })).listConversations(), 'malformed_response', 200);
  await expectError(clientWith(async () => response(200, { data: { conversations: [conversation, conversation], next_cursor: null } })).listConversations(), 'malformed_response', 200);
  await expectError(clientWith(async () => response(200, {
    data: { messages: [{ ...message, role: 'system' }], next_cursor: null }
  })).loadMessages(7), 'malformed_response', 200);
  await expectError(clientWith(async () => response(200, {
    data: { messages: [{ ...message, created_at: 'not-a-date' }], next_cursor: null }
  })).loadMessages(7), 'malformed_response', 200);
  await expectError(clientWith(async () => response(200, {
    data: { messages: [{ ...message, id: 12 }, { ...message, id: 11 }], next_cursor: null }
  })).loadMessages(7), 'malformed_response', 200);
  await expectError(listClient.listConversations('../unsafe', 20), 'invalid_request');
  await expectError(listClient.loadMessages('7'), 'invalid_request');

  assert.throws(() => createJarvisConversationClient({
    conversationsEndpoint: 'https://evil.example/conversations',
    messagesEndpoint: '/api/messages.php',
    fetchImpl: async () => response(200, {})
  }), (error) => error.type === 'configuration');

  let attempts = 0;
  await expectError(clientWith(async () => {
    attempts += 1;
    throw new TypeError('offline');
  }).listConversations(), 'network');
  assert.equal(attempts, 1);

  console.log('conversation_api_client_test: 21 scenario groups passed');
})().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
