<?php
declare(strict_types=1);

require_once __DIR__ . '/app/bootstrap.php';
jarvis_security_headers();
$currentUser = jarvis_require_page_role('user');
$persistenceEnabled = jarvis_config('chat.persistence_enabled') === true;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#050b14">
  <meta name="jarvis-csrf-token" content="<?= jarvis_escape(jarvis_csrf_token()) ?>">
  <meta name="jarvis-chat-endpoint" content="api/chat.php">
  <meta name="jarvis-conversations-endpoint" content="api/conversations.php">
  <meta name="jarvis-messages-endpoint" content="api/messages.php">
  <meta name="jarvis-persistence-enabled" content="<?= $persistenceEnabled ? 'true' : 'false' ?>">
  <meta name="description" content="JARVIS — a futuristic local AI interface demonstration.">
  <title>JARVIS // Neural Interface</title>
  <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
  <a class="skip-link" href="#chat-feed">Skip to conversation</a>

  <div class="app-shell">
    <div class="backdrop" data-sidebar-close aria-hidden="true"></div>

    <aside class="sidebar" id="sidebar" aria-label="Primary navigation">
      <div class="brand">
        <div class="brand-mark" aria-hidden="true">
          <span class="brand-orbit-accent"></span>
          <span class="brand-core"></span>
        </div>
        <div>
          <p class="brand-name">JARVIS</p>
          <p class="brand-tag">Neural interface</p>
        </div>
        <button class="icon-button sidebar-close" type="button" data-sidebar-close aria-label="Close navigation">
          <span aria-hidden="true">×</span>
        </button>
      </div>

      <button class="new-chat" id="new-chat" type="button">
        <span class="new-chat-icon" aria-hidden="true">+</span>
        <span>New Chat</span>
        <kbd>⌘ N</kbd>
      </button>

      <nav class="nav" aria-label="Workspace">
        <p class="nav-label">Workspace</p>
        <button class="nav-item is-active" type="button" data-view="chat" aria-current="page">
          <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 5h16v11H8l-4 3V5Z"/><path d="M8 9h8M8 12h5"/></svg>
          <span>Chat</span>
          <span class="nav-pulse" aria-label="active"></span>
        </button>
        <button class="nav-item" type="button" data-view="history">
          <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 12a8 8 0 1 0 2.3-5.7L4 8.5"/><path d="M4 4v4.5h4.5M12 8v5l3 2"/></svg>
          <span>Chat History</span>
        </button>
        <button class="nav-item" type="button" data-view="settings">
          <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-2.8 2.8-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.6v.2h-4V21a1.7 1.7 0 0 0-1-1.6 1.7 1.7 0 0 0-1.9.3l-.1.1L4.2 17l.1-.1a1.7 1.7 0 0 0 .3-1.9A1.7 1.7 0 0 0 3 14H2.8v-4H3a1.7 1.7 0 0 0 1.6-1 1.7 1.7 0 0 0-.3-1.9L4.2 7 7 4.2l.1.1a1.7 1.7 0 0 0 1.9.3A1.7 1.7 0 0 0 10 3v-.2h4V3a1.7 1.7 0 0 0 1 1.6 1.7 1.7 0 0 0 1.9-.3l.1-.1L19.8 7l-.1.1a1.7 1.7 0 0 0-.3 1.9 1.7 1.7 0 0 0 1.6 1h.2v4H21a1.7 1.7 0 0 0-1.6 1Z"/></svg>
          <span>Settings</span>
        </button>
        <button class="nav-item" type="button" data-view="about">
          <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7.5v.5"/></svg>
          <span>About</span>
        </button>
      </nav>

      <div class="sidebar-status">
        <div class="system-row">
          <span class="status-orb" aria-hidden="true"></span>
          <div><strong>System online</strong><span>Local demonstration</span></div>
        </div>
        <div class="signal-bars" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
      </div>
      <div class="account-strip">
        <div><span>Signed in as</span><strong><?= jarvis_escape($currentUser['display_name']) ?></strong></div>
        <form method="post" action="logout.php">
          <input type="hidden" name="_csrf_token" value="<?= jarvis_escape(jarvis_csrf_token()) ?>">
          <button type="submit">Sign out</button>
        </form>
      </div>
      <p class="version">JARVIS UI · BUILD 01.00</p>
    </aside>

    <main class="main-panel" data-workspace-view="chat">
      <header class="topbar">
        <div class="topbar-title">
          <button class="icon-button menu-button" id="menu-button" type="button" aria-label="Open navigation" aria-controls="sidebar" aria-expanded="true">
            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
          </button>
          <div>
            <p class="eyebrow">Secure channel <span>/</span> 01</p>
            <h1 id="view-title">Assistant Interface</h1>
          </div>
        </div>
        <div class="assistant-state" aria-label="Assistant status: ready">
          <div class="state-copy"><strong>JARVIS</strong><span><i></i> Ready</span></div>
          <div class="mini-core" aria-hidden="true">
            <span class="brand-orbit-accent"></span>
            <span class="mini-core-dot"></span>
          </div>
        </div>
      </header>

      <div class="workspace-particle-layer" aria-hidden="true">
        <canvas class="workspace-particle-network" data-particle-network data-particle-scope="parent" aria-hidden="true"></canvas>
      </div>

      <section class="view view-chat is-visible" id="chat-view" aria-labelledby="view-title">
        <div class="chat-feed" id="chat-feed" role="log" aria-live="polite" aria-relevant="additions">
          <div class="welcome" id="welcome">
            <div class="hero-orbit" aria-hidden="true">
              <span class="orbit orbit-one"></span><span class="orbit orbit-two"></span>
              <span class="orbit-tick tick-one"></span><span class="orbit-tick tick-two"></span>
              <div class="hero-core"><span></span></div>
            </div>
            <p class="system-kicker"><span></span> Neural link established</p>
            <h2>Good day. <em>How may I assist?</em></h2>
            <p class="welcome-copy">Your secure assistant interface is online. Ask a question to begin a conversation.</p>
            <div class="suggestions" aria-label="Suggested prompts">
              <button type="button" data-prompt="Give me a quick project status update."><span>01</span> Project status <b>↗</b></button>
              <button type="button" data-prompt="What can you help me with?"><span>02</span> Explore capabilities <b>↗</b></button>
              <button type="button" data-prompt="Run a local systems check."><span>03</span> Systems check <b>↗</b></button>
            </div>
          </div>
        </div>

        <div class="composer-region">
          <form class="composer" id="message-form">
            <label class="sr-only" for="message-input">Message JARVIS</label>
            <textarea id="message-input" rows="1" maxlength="1200" placeholder="Message JARVIS..." autocomplete="off"></textarea>
            <span class="char-count" id="char-count" aria-hidden="true">0 / 1200</span>
            <button class="send-button" id="send-button" type="submit" aria-label="Send message" disabled>
              <svg aria-hidden="true" viewBox="0 0 24 24"><path d="m5 12 14-7-4 14-3-6-7-1Z"/><path d="m12 13 7-8"/></svg>
            </button>
          </form>
          <p class="composer-note"><span>Enter</span> to send <i>·</i> <span>Shift + Enter</span> for new line <i>·</i> Secure AI channel</p>
        </div>
      </section>

      <section class="view content-view" id="history-view" aria-labelledby="history-title" hidden>
        <div class="content-card history-card">
          <span class="panel-index">ARCHIVE // 01</span>
          <h2 id="history-title">Chat History</h2>
          <p id="history-description"><?= $persistenceEnabled
            ? 'Open a saved conversation to review its messages. Sending, renaming, and deletion are not available in this read-only preview.'
            : 'Your chats stay here until you refresh or close this tab.' ?></p>
          <div id="history-status" class="history-status" role="status" aria-live="polite"></div>
          <div id="history-list" class="history-list" aria-describedby="history-description"></div>
          <button class="history-action" id="history-load-more" type="button" hidden>Load More Conversations</button>
        </div>
      </section>

      <section class="view content-view" id="settings-view" aria-labelledby="settings-title" hidden>
        <div class="content-card">
          <span class="panel-index">CONFIG // LOCAL</span>
          <h2 id="settings-title">Interface Settings</h2>
          <p>These preferences affect this device only and are not stored on a server.</p>
          <div class="setting-row">
            <div><strong>Reduce interface motion</strong><span>Minimize decorative animation and transitions.</span></div>
            <label class="switch"><input id="motion-toggle" type="checkbox"><span aria-hidden="true"></span><b class="sr-only">Reduce interface motion</b></label>
          </div>
          <div class="setting-row">
            <div><strong>High-contrast accents</strong><span>Increase the brightness of interface highlights.</span></div>
            <label class="switch"><input id="contrast-toggle" type="checkbox"><span aria-hidden="true"></span><b class="sr-only">High-contrast accents</b></label>
          </div>
          <div class="setting-row coming-soon">
            <div><strong>Voice interface</strong><span>Audio input and speech synthesis.</span></div>
            <span class="badge">Coming later</span>
          </div>
          <div class="setting-row">
            <div><strong>Recovery code</strong><span>Generate or replace your single-use password recovery code.</span></div>
            <a class="history-action" href="recovery-code.php">Manage code</a>
          </div>
        </div>
      </section>

      <section class="view content-view" id="about-view" aria-labelledby="about-title" hidden>
        <div class="content-card">
          <span class="panel-index">SYSTEM // ABOUT</span>
          <h2 id="about-title">About JARVIS</h2>
          <p>JARVIS is an original futuristic assistant interface built with semantic HTML, modern CSS, and vanilla JavaScript.</p>
          <div class="about-grid">
            <div><span>Build</span><strong>01.00</strong></div>
            <div><span>Mode</span><strong>Local demo</strong></div>
            <div><span>Connection</span><strong>Offline</strong></div>
            <div><span>AI service</span><strong>Not connected</strong></div>
          </div>
          <p class="notice">JARVIS sends chat messages to its secure server-side AI endpoint for processing. When AI integration is enabled, messages are forwarded to the configured AI provider to generate responses. Conversation history is not yet saved by JARVIS.</p>
        </div>
      </section>
    </main>
  </div>

  <script src="assets/js/particle-background.js" defer></script>
  <script src="assets/vendor/markdown-it/markdown-it.min.js" defer></script>
  <script src="assets/vendor/dompurify/purify.min.js" defer></script>
  <script src="assets/js/markdown-renderer.js" defer></script>
  <script src="assets/js/chat-api-client.js" defer></script>
  <script src="assets/js/conversation-api-client.js" defer></script>
  <script src="assets/js/app.js" defer></script>
</body>
</html>
