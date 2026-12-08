(() => {
  'use strict';

  const dom = {
    body: document.body,
    form: document.querySelector('#message-form'),
    input: document.querySelector('#message-input'),
    send: document.querySelector('#send-button'),
    feed: document.querySelector('#chat-feed'),
    mainPanel: document.querySelector('.main-panel'),
    welcome: document.querySelector('#welcome'),
    count: document.querySelector('#char-count'),
    newChat: document.querySelector('#new-chat'),
    menu: document.querySelector('#menu-button'),
    sidebar: document.querySelector('#sidebar'),
    title: document.querySelector('#view-title'),
    historyList: document.querySelector('#history-list'),
    historyStatus: document.querySelector('#history-status'),
    historyLoadMore: document.querySelector('#history-load-more'),
    motion: document.querySelector('#motion-toggle'),
    contrast: document.querySelector('#contrast-toggle')
  };

  const state = {
    messages: [], pendingRequest: null, chatSequence: 0, typingNode: null,
    history: {
      conversations: [], nextCursor: null, loaded: false, loading: false, listError: '',
      selectedId: null, messages: [], messageCursor: null,
      listGeneration: 0, messageGeneration: 0,
      listController: null, messageController: null
    }
  };
  const viewTitles = { chat: 'Assistant Interface', history: 'Chat History', settings: 'Interface Settings', about: 'About JARVIS' };
  const requestTimeoutMs = 45000;
  const mobileLayout = window.matchMedia('(max-width: 700px)');
  const csrfToken = document.querySelector('meta[name="jarvis-csrf-token"]')?.content || '';
  const chatEndpoint = document.querySelector('meta[name="jarvis-chat-endpoint"]')?.content || '';
  const persistenceEnabled = document.querySelector('meta[name="jarvis-persistence-enabled"]')?.content === 'true';
  const conversationsEndpoint = document.querySelector('meta[name="jarvis-conversations-endpoint"]')?.content || '';
  const messagesEndpoint = document.querySelector('meta[name="jarvis-messages-endpoint"]')?.content || '';
  let chatClient = null;
  let conversationClient = null;
  let conversationClientConfigurationError = false;
  try {
    chatClient = window.JarvisChatApiClient.createJarvisChatClient({ endpoint: chatEndpoint, csrfToken });
  } catch (error) {
    chatClient = null;
  }
  if (persistenceEnabled) {
    try {
      conversationClient = window.JarvisConversationApiClient.createJarvisConversationClient({
        conversationsEndpoint,
        messagesEndpoint
      });
    } catch (error) {
      conversationClient = null;
      conversationClientConfigurationError = true;
    }
  }

  const requestErrorMessages = {
    401: 'Your session has expired. Please sign in again to continue.',
    403: 'This account is not authorized to use the AI assistant.',
    419: 'Your security token has expired. Refresh the page and try again.',
    429: 'The request limit has been reached. Please wait a moment and try again.',
    503: 'The AI service is temporarily unavailable. Please try again later.',
    504: 'The AI service took too long to respond. Please try again.'
  };

  function formatTime(date = new Date()) {
    return new Intl.DateTimeFormat(undefined, { hour: '2-digit', minute: '2-digit' }).format(date);
  }

  function formatActivity(timestamp) {
    const date = timestamp instanceof Date ? timestamp : new Date(timestamp);
    if (Number.isNaN(date.getTime())) return 'Time unavailable';
    return new Intl.DateTimeFormat(undefined, {
      dateStyle: 'medium', timeStyle: 'short'
    }).format(date);
  }

  function createMessage(role, text, options = {}) {
    const article = document.createElement('article');
    article.className = `message ${role}${options.typing ? ' typing' : ''}`;
    article.setAttribute('aria-label', role === 'user' ? 'Your message' : 'JARVIS response');

    const avatar = document.createElement('div');
    avatar.className = 'message-avatar';
    avatar.setAttribute('aria-hidden', 'true');
    avatar.textContent = role === 'user' ? 'YOU' : 'J';

    const body = document.createElement('div');
    body.className = 'message-body';
    const meta = document.createElement('p');
    meta.className = 'message-meta';
    meta.textContent = `${role === 'user' ? 'You' : 'JARVIS'} // ${options.timestamp ? formatActivity(options.timestamp) : formatTime()}`;
    const bubble = document.createElement(role === 'assistant' ? 'div' : 'p');
    bubble.className = 'message-bubble';

    if (options.typing) {
      bubble.setAttribute('aria-label', 'JARVIS is composing a response');
      for (let i = 0; i < 3; i += 1) {
        const dot = document.createElement('span');
        dot.className = 'typing-dot';
        dot.setAttribute('aria-hidden', 'true');
        bubble.append(dot);
      }
    } else if (
      role === 'assistant'
      && window.JarvisMarkdownRenderer
      && typeof window.JarvisMarkdownRenderer.renderAssistantMarkdown === 'function'
    ) {
      bubble.classList.add('markdown-content');
      window.JarvisMarkdownRenderer.renderAssistantMarkdown(bubble, text);
    } else {
      bubble.textContent = text;
    }

    body.append(meta, bubble);
    article.append(avatar, body);
    return article;
  }

  function ensureMessageList() {
    let list = dom.feed.querySelector('.message-list');
    if (!list) {
      dom.welcome.hidden = true;
      dom.mainPanel.classList.add('chat-active');
      list = document.createElement('div');
      list.className = 'message-list';
      dom.feed.append(list);
    }
    return list;
  }

  function scrollToLatest() {
    requestAnimationFrame(() => { dom.feed.scrollTop = dom.feed.scrollHeight; });
  }

  function setTyping(show) {
    if (show) {
      state.typingNode = createMessage('assistant', '', { typing: true });
      ensureMessageList().append(state.typingNode);
    } else if (state.typingNode) {
      state.typingNode.remove();
      state.typingNode = null;
    }
    dom.feed.setAttribute('aria-busy', String(show));
    scrollToLatest();
  }

  function addMessage(role, text) {
    ensureMessageList().append(createMessage(role, text));
    state.messages.push({ role, text, time: new Date() });
    renderHistory();
    scrollToLatest();
  }

  function errorMessage(error, timedOut) {
    if (timedOut) return requestErrorMessages[504];
    if (error && error.type === 'configuration') return 'The secure AI channel is unavailable. Refresh the page and try again.';
    if (error && error.type === 'network') return 'A network error prevented the request. Check your connection and try again.';
    if (error && error.type === 'malformed_response') return 'The assistant returned an unreadable response. Please try again.';
    if (error && error.type === 'http' && requestErrorMessages[error.status]) return requestErrorMessages[error.status];
    return 'The assistant could not complete the request. Please try again.';
  }

  async function sendMessage(rawMessage) {
    const message = rawMessage.trim();
    if (!message || state.pendingRequest || state.history.selectedId !== null) return;
    addMessage('user', message);
    dom.input.value = '';
    updateComposer();
    setTyping(true);

    const controller = new AbortController();
    const chatId = state.chatSequence;
    const pending = { controller, chatId, timedOut: false, timeoutId: null };
    pending.timeoutId = window.setTimeout(() => {
      pending.timedOut = true;
      controller.abort();
    }, requestTimeoutMs);
    state.pendingRequest = pending;
    updateComposer();

    try {
      if (!chatClient) {
        const configurationError = new Error('configuration');
        configurationError.type = 'configuration';
        throw configurationError;
      }
      const reply = await chatClient.send(message, controller.signal);
      if (state.pendingRequest === pending && state.chatSequence === chatId) {
        setTyping(false);
        addMessage('assistant', reply);
      }
    } catch (error) {
      const cancelledByNewChat = error && error.name === 'AbortError' && !pending.timedOut;
      if (!cancelledByNewChat && state.pendingRequest === pending && state.chatSequence === chatId) {
        setTyping(false);
        addMessage('assistant', errorMessage(error, pending.timedOut));
      }
    } finally {
      window.clearTimeout(pending.timeoutId);
      if (state.pendingRequest === pending) {
        state.pendingRequest = null;
        setTyping(false);
        updateComposer();
        dom.input.focus();
      }
    }
  }

  function updateComposer() {
    const length = dom.input.value.length;
    const readOnlyConversation = state.history.selectedId !== null;
    dom.input.disabled = readOnlyConversation;
    dom.input.placeholder = readOnlyConversation ? 'Saved conversation · read-only' : 'Message JARVIS...';
    dom.send.disabled = readOnlyConversation || length === 0 || dom.input.value.trim().length === 0 || Boolean(state.pendingRequest);
    dom.count.textContent = `${length} / 1200`;
    dom.input.style.height = 'auto';
    dom.input.style.height = `${Math.min(dom.input.scrollHeight, 130)}px`;
    if (persistenceEnabled && dom.mainPanel.dataset.workspaceView === 'history') renderPersistentHistory();
  }

  function renderSessionHistory() {
    dom.historyList.replaceChildren();
    dom.historyStatus.textContent = '';
    dom.historyLoadMore.hidden = true;
    const userMessages = state.messages.filter((message) => message.role === 'user');
    if (!userMessages.length) {
      const empty = document.createElement('p');
      empty.className = 'history-placeholder';
      empty.textContent = 'No messages in this session yet.';
      dom.historyList.append(empty);
      return;
    }
    userMessages.slice().reverse().forEach((message) => {
      const item = document.createElement('div');
      item.className = 'history-item';
      item.textContent = message.text.length > 90 ? `${message.text.slice(0, 90)}…` : message.text;
      const time = document.createElement('span');
      time.textContent = `This session · ${formatTime(message.time)}`;
      item.append(time);
      dom.historyList.append(item);
    });
  }

  function conversationErrorMessage(error) {
    if (error && error.type === 'configuration') return 'Conversation history is unavailable on this page.';
    if (error && error.type === 'network') return 'A network error prevented conversation history from loading.';
    if (error && error.type === 'malformed_response') return 'Conversation history returned an unreadable response.';
    if (error && error.type === 'http') {
      if (error.status === 401) return 'Your session has expired. Please sign in again.';
      if (error.status === 404) return 'That conversation is unavailable or no longer exists.';
      if (error.status === 419) return 'Your security token has expired. Refresh the page and try again.';
      if (error.status === 429) return 'Conversation history is temporarily rate limited. Please wait and retry.';
      if (error.status === 503) return 'Conversation history is temporarily unavailable.';
    }
    return 'Conversation history could not be loaded.';
  }

  function renderPersistentHistory() {
    dom.historyList.replaceChildren();
    dom.historyStatus.replaceChildren();
    dom.historyLoadMore.hidden = !state.history.nextCursor || state.history.loading;
    dom.historyLoadMore.disabled = state.history.loading || Boolean(state.pendingRequest);

    if (conversationClientConfigurationError) {
      dom.historyStatus.textContent = 'Conversation history is unavailable on this page.';
      return;
    }
    if (state.history.loading && !state.history.loaded) {
      dom.historyStatus.textContent = 'Loading saved conversations…';
      return;
    }
    if (state.history.listError) {
      const message = document.createElement('span');
      message.textContent = state.history.listError;
      const retry = document.createElement('button');
      retry.className = 'history-action history-retry';
      retry.type = 'button';
      retry.textContent = 'Retry';
      retry.addEventListener('click', () => loadConversations(false));
      dom.historyStatus.append(message, retry);
      return;
    }
    if (!state.history.conversations.length) {
      dom.historyStatus.textContent = 'No saved conversations are available.';
      return;
    }
    dom.historyStatus.textContent = state.history.loading ? 'Loading more conversations…' : '';
    state.history.conversations.forEach((conversation) => {
      const item = document.createElement('button');
      item.className = 'history-item history-conversation';
      item.type = 'button';
      item.dataset.conversationId = String(conversation.id);
      item.disabled = Boolean(state.pendingRequest);
      item.setAttribute('aria-pressed', String(state.history.selectedId === conversation.id));
      if (state.history.selectedId === conversation.id) item.classList.add('is-selected');

      const title = document.createElement('strong');
      title.textContent = conversation.title;
      const time = document.createElement('span');
      time.textContent = `Last activity · ${formatActivity(conversation.lastMessageAt || conversation.createdAt)}`;
      item.append(title, time);
      item.addEventListener('click', () => openConversation(conversation.id));
      dom.historyList.append(item);
    });
  }

  function renderHistory() {
    if (persistenceEnabled) renderPersistentHistory();
    else renderSessionHistory();
  }

  async function loadConversations(append = false) {
    if (!persistenceEnabled || !conversationClient || state.history.loading) return;
    const cursor = append ? state.history.nextCursor : null;
    if (append && !cursor) return;

    state.history.listGeneration += 1;
    const generation = state.history.listGeneration;
    state.history.listController?.abort();
    const controller = new AbortController();
    state.history.listController = controller;
    state.history.loading = true;
    state.history.listError = '';
    renderPersistentHistory();

    try {
      const result = await conversationClient.listConversations(cursor, 20, controller.signal);
      if (generation !== state.history.listGeneration || controller.signal.aborted) return;
      state.history.conversations = append
        ? state.history.conversations.concat(result.conversations)
        : result.conversations;
      state.history.nextCursor = result.nextCursor;
      state.history.loaded = true;
    } catch (error) {
      if (error && error.name === 'AbortError') return;
      if (generation === state.history.listGeneration) {
        state.history.listError = conversationErrorMessage(error);
        state.history.loaded = true;
      }
    } finally {
      if (generation === state.history.listGeneration) {
        state.history.loading = false;
        state.history.listController = null;
        renderPersistentHistory();
      }
    }
  }

  function renderSavedMessages(preserveScroll = false) {
    const previousHeight = dom.feed.scrollHeight;
    const previousTop = dom.feed.scrollTop;
    const list = ensureMessageList();
    list.replaceChildren();

    if (state.history.messageCursor) {
      const loadOlder = document.createElement('button');
      loadOlder.className = 'history-action older-messages';
      loadOlder.type = 'button';
      loadOlder.textContent = 'Load Older Messages';
      loadOlder.addEventListener('click', () => loadConversationMessages(state.history.selectedId, true));
      list.append(loadOlder);
    }

    state.history.messages.forEach((message) => {
      list.append(createMessage(message.role, message.content, { timestamp: message.createdAt }));
    });
    if (!state.history.messages.length) {
      const empty = document.createElement('p');
      empty.className = 'saved-message-status';
      empty.textContent = 'This saved conversation has no messages.';
      list.append(empty);
    }

    requestAnimationFrame(() => {
      if (preserveScroll) dom.feed.scrollTop = previousTop + (dom.feed.scrollHeight - previousHeight);
      else dom.feed.scrollTop = dom.feed.scrollHeight;
    });
  }

  function showSavedMessageStatus(text) {
    dom.welcome.hidden = true;
    dom.mainPanel.classList.add('chat-active');
    let status = dom.feed.querySelector('.saved-message-status');
    if (!status) {
      status = document.createElement('p');
      status.className = 'saved-message-status';
      status.setAttribute('role', 'status');
      dom.feed.replaceChildren(status);
    }
    status.textContent = text;
  }

  async function loadConversationMessages(conversationId, older = false) {
    if (!persistenceEnabled || !conversationClient || !Number.isSafeInteger(conversationId) || conversationId <= 0) return;
    if (state.pendingRequest || state.history.messageController) return;
    const cursor = older ? state.history.messageCursor : null;
    if (older && !cursor) return;

    if (!older) {
      state.history.messageGeneration += 1;
      state.history.messages = [];
      state.history.messageCursor = null;
      showSavedMessageStatus('Loading saved messages…');
    }
    const generation = state.history.messageGeneration;
    const controller = new AbortController();
    state.history.messageController = controller;

    try {
      const result = await conversationClient.loadMessages(conversationId, cursor, 50, controller.signal);
      if (
        generation !== state.history.messageGeneration
        || state.history.selectedId !== conversationId
        || controller.signal.aborted
      ) return;
      state.history.messages = older
        ? result.messages.concat(state.history.messages)
        : result.messages;
      state.history.messageCursor = result.nextCursor;
      renderSavedMessages(older);
    } catch (error) {
      if (error && error.name === 'AbortError') return;
      if (generation === state.history.messageGeneration && state.history.selectedId === conversationId) {
        if (older) {
          const list = dom.feed.querySelector('.message-list');
          const status = document.createElement('p');
          status.className = 'saved-message-error';
          status.setAttribute('role', 'status');
          status.textContent = conversationErrorMessage(error);
          list?.prepend(status);
        } else {
          showSavedMessageStatus(conversationErrorMessage(error));
        }
      }
    } finally {
      if (generation === state.history.messageGeneration) state.history.messageController = null;
    }
  }

  function openConversation(conversationId) {
    if (!persistenceEnabled || state.pendingRequest) return;
    const conversation = state.history.conversations.find((item) => item.id === conversationId);
    if (!conversation) return;
    if (state.history.messageController) {
      state.history.messageGeneration += 1;
      state.history.messageController.abort();
      state.history.messageController = null;
    }
    state.history.selectedId = conversationId;
    state.chatSequence += 1;
    renderPersistentHistory();
    showView('chat');
    dom.title.textContent = conversation.title;
    updateComposer();
    loadConversationMessages(conversationId);
  }

  function closeSidebar() {
    dom.body.classList.remove('sidebar-open');
    syncSidebarControl();
  }

  function syncSidebarControl() {
    const expanded = mobileLayout.matches
      ? dom.body.classList.contains('sidebar-open')
      : !dom.body.classList.contains('sidebar-collapsed');
    dom.menu.setAttribute('aria-expanded', String(expanded));
  }

  function showView(viewName) {
    const previousView = dom.mainPanel.dataset.workspaceView;
    if (previousView === 'history' && viewName !== 'history' && state.history.listController) {
      state.history.listGeneration += 1;
      state.history.listController.abort();
      state.history.listController = null;
      state.history.loading = false;
    }
    if (previousView === 'chat' && viewName !== 'chat' && state.history.messageController) {
      state.history.messageGeneration += 1;
      state.history.messageController.abort();
      state.history.messageController = null;
    }
    document.querySelectorAll('.view').forEach((view) => {
      const visible = view.id === `${viewName}-view`;
      view.hidden = !visible;
      view.classList.toggle('is-visible', visible);
    });
    document.querySelectorAll('[data-view]').forEach((button) => {
      const active = button.dataset.view === viewName;
      button.classList.toggle('is-active', active);
      if (active) button.setAttribute('aria-current', 'page');
      else button.removeAttribute('aria-current');
    });
    dom.title.textContent = viewTitles[viewName];
    dom.mainPanel.dataset.workspaceView = viewName;
    closeSidebar();
    if (viewName === 'history') {
      renderHistory();
      if (persistenceEnabled && !state.history.loaded && !state.history.loading) loadConversations(false);
    }
  }

  function startNewChat() {
    state.chatSequence += 1;
    if (state.pendingRequest) {
      window.clearTimeout(state.pendingRequest.timeoutId);
      state.pendingRequest.controller.abort();
      state.pendingRequest = null;
    }
    setTyping(false);
    state.history.messageGeneration += 1;
    state.history.messageController?.abort();
    state.history.messageController = null;
    state.history.selectedId = null;
    state.history.messages = [];
    state.history.messageCursor = null;
    state.messages = [];
    dom.feed.querySelector('.message-list')?.remove();
    dom.welcome.hidden = false;
    dom.mainPanel.classList.remove('chat-active');
    renderHistory();
    showView('chat');
    dom.input.value = '';
    updateComposer();
    dom.input.focus();
  }

  dom.form.addEventListener('submit', (event) => {
    event.preventDefault();
    sendMessage(dom.input.value);
  });
  dom.input.addEventListener('input', updateComposer);
  dom.input.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
      event.preventDefault();
      sendMessage(dom.input.value);
    }
  });
  dom.newChat.addEventListener('click', startNewChat);
  dom.historyLoadMore.addEventListener('click', () => loadConversations(true));
  dom.menu.addEventListener('click', () => {
    if (mobileLayout.matches) {
      dom.body.classList.add('sidebar-open');
    } else {
      dom.body.classList.remove('sidebar-collapsed');
    }
    syncSidebarControl();
    dom.sidebar.querySelector('.sidebar-close').focus();
  });
  document.querySelectorAll('[data-sidebar-close]').forEach((button) => {
    button.addEventListener('click', () => {
      if (!mobileLayout.matches) dom.body.classList.add('sidebar-collapsed');
      closeSidebar();
      dom.menu.focus();
    });
  });
  document.querySelectorAll('[data-view]').forEach((button) => button.addEventListener('click', () => showView(button.dataset.view)));
  document.querySelectorAll('[data-prompt]').forEach((button) => button.addEventListener('click', () => sendMessage(button.dataset.prompt)));
  dom.motion.addEventListener('change', () => dom.body.classList.toggle('reduce-motion', dom.motion.checked));
  dom.contrast.addEventListener('change', () => dom.body.classList.toggle('high-contrast', dom.contrast.checked));
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') closeSidebar();
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'n') {
      event.preventDefault();
      startNewChat();
    }
  });
  mobileLayout.addEventListener('change', closeSidebar);

  syncSidebarControl();
  renderHistory();
  updateComposer();
})();
