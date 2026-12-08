(() => {
  'use strict';

  const output = document.querySelector('#test-output');
  const results = [];
  const parameters = new URLSearchParams(location.search);
  const disabled = parameters.get('disabled') === '1';
  const errorStatus = Number(parameters.get('error')) || 0;
  const wait = (milliseconds = 0) => new Promise((resolve) => setTimeout(resolve, milliseconds));
  const until = async (predicate, timeout = 1500) => {
    const started = performance.now();
    while (!predicate()) {
      if (performance.now() - started > timeout) throw new Error('Timed out waiting for browser state.');
      await wait(10);
    }
  };
  const check = (name, condition) => {
    if (!condition) throw new Error(name);
    results.push(name);
  };

  async function runDisabledTests() {
    document.querySelector('[data-view="history"]').click();
    await wait(30);
    check('disabled flag makes zero conversation API requests', !window.__historyFixture.requests.some((request) => request.path.includes('conversations') || request.path.includes('messages')));
    check('disabled history retains session-only empty state', document.querySelector('#history-list').textContent.includes('No messages in this session'));
    document.querySelector('[data-view="chat"]').click();
    const input = document.querySelector('#message-input');
    input.value = 'Session message';
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
    await until(() => document.querySelector('.message.assistant:not(.typing)')?.textContent.includes('Session reply'));
    check('existing session-only chat remains functional', document.querySelector('.message.assistant').textContent.includes('Session reply'));
    document.querySelector('[data-view="history"]').click();
    check('session history remains available while disabled', document.querySelector('#history-list').textContent.includes('Session message'));
  }

  async function runEnabledTests() {
    document.querySelector('[data-view="history"]').click();
    await until(() => document.querySelectorAll('.history-conversation').length === 2);
    check('valid conversations render', document.querySelectorAll('.history-conversation').length === 2);
    document.querySelector('.history-conversation').focus();
    check('conversation controls are keyboard focusable buttons', document.activeElement === document.querySelector('.history-conversation'));
    check('conversation titles use text rather than HTML', !document.querySelector('#history-list img') && document.querySelector('.history-conversation strong').textContent.startsWith('<img'));
    check('conversation timestamps render', document.querySelector('.history-conversation span').textContent.includes('Last activity'));
    check('conversation pagination control appears', !document.querySelector('#history-load-more').hidden);
    document.querySelector('#history-load-more').click();
    await until(() => document.querySelectorAll('.history-conversation').length === 3);
    check('conversation pagination appends results', document.querySelectorAll('.history-conversation').length === 3);

    document.querySelector('[data-conversation-id="7"]').click();
    await until(() => window.__historyFixture.requests.some((request) => request.search.includes('conversation_id=7')));
    document.querySelector('[data-view="history"]').click();
    document.querySelector('[data-conversation-id="8"]').click();
    await until(() => document.querySelector('.message-bubble')?.textContent.includes('Current conversation'));
    window.__historyFixture.releaseDelayed();
    await wait(50);
    check('stale conversation response is rejected', !document.querySelector('#chat-feed').textContent.includes('Safe bold'));
    check('selected saved conversation is read-only', document.querySelector('#message-input').disabled);

    document.querySelector('[data-view="history"]').click();
    document.querySelector('[data-conversation-id="7"]').click();
    window.__historyFixture.releaseDelayed();
    await until(() => document.querySelectorAll('.message').length === 2);
    check('stored user messages remain plain text', !document.querySelector('.message.user img') && document.querySelector('.message.user .message-bubble').textContent.startsWith('<img'));
    check('stored assistant Markdown uses the secure renderer', Boolean(document.querySelector('.message.assistant strong')));
    check('stored assistant scripts remain inert', !document.querySelector('.message.assistant script'));
    check('older-message pagination control appears', Boolean(document.querySelector('.older-messages')));
    document.querySelector('.older-messages').click();
    await until(() => document.querySelectorAll('.message').length === 3);
    check('older messages prepend in order', document.querySelector('.message .message-bubble').textContent === 'Older message');
    check('New Chat restores writable session chat', (() => { document.querySelector('#new-chat').click(); return !document.querySelector('#message-input').disabled; })());
  }

  async function runErrorTests() {
    const expected = {
      401: 'session has expired',
      404: 'unavailable or no longer exists',
      419: 'security token has expired',
      429: 'temporarily rate limited',
      503: 'temporarily unavailable'
    };
    document.querySelector('[data-view="history"]').click();
    await until(() => Boolean(document.querySelector('.history-retry')));
    check(`HTTP ${errorStatus} renders a sanitized retryable state`, document.querySelector('#history-status').textContent.includes(expected[errorStatus]));
    check(`HTTP ${errorStatus} exposes no server detail`, !document.querySelector('#history-status').textContent.includes('fixture_error'));
  }

  function runCommonChecks() {
    const panel = document.querySelector('.main-panel');
    check('workspace has no page-wide horizontal overflow', panel.scrollWidth <= panel.clientWidth);
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) {
      const duration = Number.parseFloat(getComputedStyle(document.querySelector('.content-card')).animationDuration);
      check('reduced motion shortens interface animation', Number.isFinite(duration) && duration <= 0.001);
    }
  }

  (errorStatus ? runErrorTests() : (disabled ? runDisabledTests() : runEnabledTests()))
    .then(() => {
      runCommonChecks();
      output.dataset.status = 'passed';
      output.textContent = `${results.length} browser assertions passed\n${results.join('\n')}`;
    })
    .catch((error) => {
      output.dataset.status = 'failed';
      output.textContent = `${error.stack || error}\nRequests: ${JSON.stringify(window.__historyFixture.requests)}`;
      throw error;
    });
})();
