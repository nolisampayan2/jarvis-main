'use strict';

(() => {
  const output = document.querySelector('#test-output');
  let passed = 0;
  const failures = [];

  function test(name, callback) {
    try {
      callback();
      passed += 1;
    } catch (error) {
      failures.push(`${name}: ${error.message}`);
    }
  }

  function assert(condition, message) {
    if (!condition) throw new Error(message);
  }

  function render(markdown) {
    const container = document.createElement('div');
    const formatted = window.JarvisMarkdownRenderer.renderAssistantMarkdown(container, markdown);
    assert(formatted === true, 'Expected formatted rendering.');
    return container;
  }

  test('bold and italic', () => {
    const result = render('**bold** and *italic*');
    assert(result.querySelector('strong')?.textContent === 'bold', 'Bold markup missing.');
    assert(result.querySelector('em')?.textContent === 'italic', 'Italic markup missing.');
  });

  test('subordinate headings', () => {
    const result = render('# One\n## Two\n### Three');
    assert(result.querySelectorAll('h3').length === 2, 'Top headings were not remapped to h3.');
    assert(result.querySelector('h4')?.textContent === 'Three', 'Third-level heading was not remapped.');
    assert(!result.querySelector('h1, h2'), 'Page-level headings survived.');
  });

  test('ordered and unordered lists', () => {
    const result = render('- Alpha\n- Beta\n\n1. One\n2. Two');
    assert(result.querySelectorAll('ul li').length === 2, 'Unordered list missing.');
    assert(result.querySelectorAll('ol li').length === 2, 'Ordered list missing.');
  });

  test('table and scrolling wrapper', () => {
    const result = render('| Name | Value |\n| --- | --- |\n| Core | Online |');
    const wrapper = result.querySelector('.markdown-table-scroll');
    assert(wrapper?.querySelector('table'), 'Table wrapper missing.');
    assert(wrapper.getAttribute('role') === 'region' && wrapper.tabIndex === 0, 'Table is not keyboard accessible.');
  });

  test('inline and fenced code', () => {
    const result = render('Use `const x = 1` now.\n\n```js\nalert("text only");\n```');
    assert(result.querySelector('p code')?.textContent === 'const x = 1', 'Inline code missing.');
    assert(result.querySelector('pre code')?.textContent.includes('alert'), 'Fenced code missing.');
    assert(result.querySelector('pre')?.tabIndex === 0, 'Code block is not keyboard accessible.');
  });

  test('safe links hardened', () => {
    const result = render('[Open](https://example.com/path)');
    const link = result.querySelector('a');
    assert(link?.href === 'https://example.com/path', 'HTTPS link missing.');
    assert(link.target === '_blank' && link.rel === 'noopener noreferrer', 'Link hardening missing.');
  });

  test('unsafe protocols rejected', () => {
    for (const protocol of ['javascript:alert(1)', 'data:text/html,test', 'vbscript:msgbox(1)']) {
      const result = render(`[blocked](${protocol})`);
      assert(!result.querySelector('a[href]'), `Unsafe protocol survived: ${protocol}`);
    }
  });

  test('raw HTML and XSS remain inert', () => {
    window.__jarvisXss = 0;
    const result = render('<script>window.__jarvisXss=1</script>\n<img src=x onerror="window.__jarvisXss=2">\n<svg onload="window.__jarvisXss=3"></svg>');
    assert(window.__jarvisXss === 0, 'Injected script executed.');
    assert(!result.querySelector('script, img, svg, iframe, form, style'), 'Unsafe element survived.');
    assert(result.textContent.includes('<script>'), 'Raw HTML was not preserved as inert text.');
  });

  test('untrusted attributes removed', () => {
    const result = render('[safe](https://example.com "title")');
    const link = result.querySelector('a');
    assert(link && !link.hasAttribute('id') && !link.hasAttribute('style') && !link.hasAttribute('class'), 'Untrusted attributes survived.');
  });

  test('malformed markdown remains readable', () => {
    const source = '**open [broken](https://example.com';
    const result = render(source);
    assert(result.textContent.includes('open'), 'Malformed content disappeared.');
  });

  test('long table cell remains contained', () => {
    const result = render(`| Data |\n| --- |\n| ${'x'.repeat(5000)} |`);
    assert(result.querySelector('.markdown-table-scroll table'), 'Long table was not wrapped.');
  });

  test('missing dependency falls back to textContent', () => {
    const renderer = window.JarvisMarkdownRenderer.createRenderer({
      markdownFactory: null,
      purifier: null,
      documentRef: document,
      locationHref: window.location.href
    });
    const container = document.createElement('div');
    assert(renderer.renderAssistantMarkdown(container, '<img src=x onerror=alert(1)>') === false, 'Fallback did not report plain text.');
    assert(container.textContent === '<img src=x onerror=alert(1)>' && !container.querySelector('img'), 'Fallback was not safe plain text.');
  });

  test('URL policy permits only explicit HTTP and HTTPS', () => {
    const renderer = window.JarvisMarkdownRenderer.createRenderer();
    assert(renderer.safeAbsoluteUrl('http://example.com')?.startsWith('http://'), 'HTTP was rejected.');
    assert(renderer.safeAbsoluteUrl('https://example.com')?.startsWith('https://'), 'HTTPS was rejected.');
    assert(renderer.safeAbsoluteUrl('/relative') === null, 'Relative URL was unexpectedly accepted.');
    assert(renderer.safeAbsoluteUrl('javascript:alert(1)') === null, 'JavaScript URL was accepted.');
  });

  const result = { passed, failed: failures.length, failures };
  window.JarvisMarkdownRenderer.renderAssistantMarkdown(
    document.querySelector('#visual-markdown'),
    '### Secure Markdown\n\n**Bold**, *italic*, and `inline code` remain readable.\n\n' +
      '| Component | Status | Notes |\n| --- | --- | --- |\n| Parser | Online | Long cells scroll inside the response without widening the page. |\n' +
      '\n```js\nconst channel = "secure";\nconsole.log(channel);\n```\n\n> Untrusted HTML remains inert.'
  );
  output.textContent = failures.length === 0
    ? `PASS: ${passed} Markdown renderer browser checks`
    : `FAIL: ${failures.join(' | ')}`;
  document.documentElement.dataset.testResult = failures.length === 0 ? 'pass' : 'fail';
  window.__jarvisMarkdownTestResult = result;
})();
