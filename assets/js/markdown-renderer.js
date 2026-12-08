(() => {
  'use strict';

  const allowedTags = [
    'a', 'blockquote', 'br', 'code', 'del', 'em', 'h3', 'h4', 'h5', 'hr',
    'li', 'ol', 'p', 'pre', 'strong', 'table', 'tbody', 'td', 'th', 'thead', 'tr', 'ul'
  ];
  const allowedAttributes = ['href', 'title'];
  const safeProtocols = new Set(['http:', 'https:']);

  function createRenderer({ markdownFactory, purifier, documentRef, locationHref } = {}) {
    const options = arguments[0] || {};
    const documentObject = Object.prototype.hasOwnProperty.call(options, 'documentRef')
      ? documentRef : (typeof document !== 'undefined' ? document : null);
    const markdownConstructor = Object.prototype.hasOwnProperty.call(options, 'markdownFactory')
      ? markdownFactory : (typeof window !== 'undefined' ? window.markdownit : null);
    const sanitizer = Object.prototype.hasOwnProperty.call(options, 'purifier')
      ? purifier : (typeof window !== 'undefined' ? window.DOMPurify : null);
    const baseUrl = locationHref || (typeof window !== 'undefined' ? window.location.href : 'https://localhost/');
    let parser = null;

    function plainText(container, source) {
      container.textContent = typeof source === 'string' ? source : '';
      return false;
    }

    function safeAbsoluteUrl(value) {
      if (typeof value !== 'string' || !/^[a-z][a-z0-9+.-]*:/i.test(value.trim())) return null;
      try {
        const parsed = new URL(value, baseUrl);
        return safeProtocols.has(parsed.protocol.toLowerCase()) ? parsed.href : null;
      } catch (error) {
        return null;
      }
    }

    function getParser() {
      if (parser) return parser;
      if (typeof markdownConstructor !== 'function') return null;
      parser = markdownConstructor({ html: false, linkify: false, breaks: true, typographer: false });
      parser.validateLink = (url) => safeAbsoluteUrl(url) !== null;

      const headingMap = { h1: 'h3', h2: 'h3', h3: 'h4', h4: 'h5', h5: 'h5', h6: 'h5' };
      parser.renderer.rules.heading_open = (tokens, index) => `<${headingMap[tokens[index].tag] || 'h5'}>`;
      parser.renderer.rules.heading_close = (tokens, index) => `</${headingMap[tokens[index].tag] || 'h5'}>`;
      return parser;
    }

    function hardenFragment(fragment) {
      fragment.querySelectorAll('a').forEach((link) => {
        const safeUrl = safeAbsoluteUrl(link.getAttribute('href') || '');
        if (!safeUrl) {
          link.removeAttribute('href');
          link.removeAttribute('title');
          return;
        }
        link.setAttribute('href', safeUrl);
        link.setAttribute('target', '_blank');
        link.setAttribute('rel', 'noopener noreferrer');
      });

      fragment.querySelectorAll('table').forEach((table) => {
        const wrapper = documentObject.createElement('div');
        wrapper.className = 'markdown-table-scroll';
        wrapper.tabIndex = 0;
        wrapper.setAttribute('role', 'region');
        wrapper.setAttribute('aria-label', 'Scrollable response table');
        table.parentNode.insertBefore(wrapper, table);
        wrapper.append(table);
      });

      fragment.querySelectorAll('pre').forEach((block) => {
        block.tabIndex = 0;
        block.setAttribute('aria-label', 'Scrollable code block');
      });
    }

    function renderAssistantMarkdown(container, source) {
      if (!container || typeof container.replaceChildren !== 'function' || typeof source !== 'string') {
        return container ? plainText(container, source) : false;
      }

      try {
        const activeParser = getParser();
        if (!activeParser || !sanitizer || typeof sanitizer.sanitize !== 'function' || !documentObject) {
          return plainText(container, source);
        }
        const parsed = activeParser.render(source);
        const fragment = sanitizer.sanitize(parsed, {
          ALLOWED_TAGS: allowedTags,
          ALLOWED_ATTR: allowedAttributes,
          ALLOW_ARIA_ATTR: false,
          ALLOW_DATA_ATTR: false,
          FORBID_TAGS: ['form', 'iframe', 'math', 'object', 'script', 'style', 'svg', 'template'],
          KEEP_CONTENT: true,
          RETURN_DOM_FRAGMENT: true,
          SANITIZE_DOM: true
        });
        if (!fragment || fragment.nodeType !== 11 || typeof fragment.querySelectorAll !== 'function') {
          return plainText(container, source);
        }
        hardenFragment(fragment);
        container.replaceChildren(fragment);
        return true;
      } catch (error) {
        return plainText(container, source);
      }
    }

    return { renderAssistantMarkdown, safeAbsoluteUrl };
  }

  const defaultRenderer = createRenderer();
  const api = {
    createRenderer,
    renderAssistantMarkdown: defaultRenderer.renderAssistantMarkdown
  };
  if (typeof window !== 'undefined') window.JarvisMarkdownRenderer = api;
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
})();
