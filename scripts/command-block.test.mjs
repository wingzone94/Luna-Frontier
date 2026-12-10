// Run after bun run build with the Playwright browsers installed.
import assert from 'node:assert/strict';
import test from 'node:test';
import { chromium, webkit } from 'playwright';

const command = '\n  echo <b>文字</b> & "quotes" &lt;\n\n\t' + 'long-command-'.repeat(40) + '\n\n';

function commandBlock(text, environment) {
  return `<div class="wp-block-luna-frontier-command lf-command">
    <div class="lf-command__header">
      <span class="lf-command__environment">${environment}</span>
      <button class="lf-command__copy" type="button" data-copied="Copied" data-copy-failed="Copy failed. Copy the selected text manually." hidden>Copy command</button>
    </div>
    <div class="lf-command__status" role="status" aria-atomic="true"></div>
    <pre class="lf-command__body" tabindex="0" aria-label="Command text"><code class="lf-command__text">${text}</code></pre>
    <p class="lf-command__description">Extra information</p>
  </div>`;
}

for (const engine of [chromium, webkit]) {
  test(`command block preserves exact text and supports manual copy in ${engine.name()}`, async () => {
    const browser = await engine.launch();
    try {
      const page = await browser.newPage({ viewport: { width: 320, height: 800 }, reducedMotion: 'reduce' });
      const escaped = command.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');
      await page.setContent(`<!doctype html><html lang="ja"><body class="single lf-theme is-loaded">
        <main class="m3-article__body">
          ${commandBlock(escaped, 'PowerShell')}
          ${commandBlock('say hello', 'Minecraft')}
          ${commandBlock('', 'Linux')}
        </main></body></html>`);
      await page.addStyleTag({ path: 'dist/css/style.css' });
      await page.addStyleTag({ path: 'dist/css/luna-style.css' });
      await page.addStyleTag({ path: 'blocks/command/style.css' });

      const block = page.locator('.lf-command').first();
      const pre = block.locator('pre');
      const button = block.getByRole('button', { name: 'Copy command' });
      const status = block.getByRole('status');
      const manual = block.getByRole('textbox', { name: 'Command text' });
      const selectedText = () => manual.evaluate(el => el.value.slice(el.selectionStart, el.selectionEnd));
      assert.equal(await button.isVisible(), false);
      assert.equal(await pre.locator('code').textContent(), command);
      assert.equal(await pre.locator('code *').count(), 0);
      const light = await pre.evaluate(el => getComputedStyle(el).backgroundColor);
      await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
      assert.notEqual(await pre.evaluate(el => getComputedStyle(el).backgroundColor), light);
      assert(await pre.evaluate(el =>
        el.scrollWidth > el.clientWidth && document.documentElement.scrollWidth === 320
      ));
      assert.equal(await pre.evaluate(el => getComputedStyle(el).whiteSpace), 'pre');

      await page.evaluate(() => {
        Object.defineProperty(navigator, 'clipboard', {
          configurable: true,
          value: { writeText: async (text) => { window.testClipboard = text; } },
        });
      });
      await page.addScriptTag({ path: 'blocks/command/view.js' });
      assert.equal(await page.locator('.lf-command').nth(2).getByRole('button').count(), 0);

      await pre.focus();
      await page.keyboard.press('ArrowRight');
      assert(await pre.evaluate(el => el.scrollLeft > 0));
      await page.keyboard.press('ArrowLeft');
      assert.equal(await pre.evaluate(el => el.scrollLeft), 0);

      await button.focus();
      await page.keyboard.press('Enter');
      await status.getByText('Copied', { exact: true }).waitFor();
      assert.equal(await page.evaluate(() => window.testClipboard), command);
      assert.equal(await page.locator('.lf-command').nth(1).getByRole('status').textContent(), '');

      await page.evaluate(() => {
        navigator.clipboard.writeText = async () => { throw new DOMException('Denied', 'NotAllowedError'); };
      });
      await page.keyboard.press('Space');
      await status.getByText('Copy failed. Copy the selected text manually.').waitFor();
      assert.equal(await selectedText(), command);
      assert(await manual.evaluate(el => el.readOnly && el === document.activeElement));
      assert(await manual.evaluate(el => el.scrollWidth > el.clientWidth && document.documentElement.scrollWidth === 320));
      assert((await status.boundingBox()).y < (await manual.boundingBox()).y);
      assert.equal(await pre.isVisible(), false);
      assert.equal(await status.getAttribute('aria-atomic'), 'true');

      await page.evaluate(() => {
        Object.defineProperty(navigator, 'clipboard', { value: undefined, configurable: true });
        document.execCommand = commandName => {
          const field = document.activeElement;
          window.testClipboard = field.value.slice(field.selectionStart, field.selectionEnd);
          return commandName === 'copy';
        };
      });
      await button.focus();
      await page.keyboard.press('Enter');
      await status.getByText('Copied', { exact: true }).waitFor();
      assert.equal(await page.evaluate(() => window.testClipboard), command);
      assert(await button.evaluate(el => el === document.activeElement));
      assert.equal(await page.locator('.lf-command__clipboard').count(), 0);
      await page.evaluate(() => { document.execCommand = () => false; });
      await button.focus();
      await page.keyboard.press('Enter');
      await status.getByText('Copy failed. Copy the selected text manually.').waitFor();
      assert(await manual.evaluate(el => el === document.activeElement));
      assert.equal(await selectedText(), command);

      // A successful retry can finish while the reader is in the old fallback.
      // Restore the equivalent command before hiding the currently focused field.
      await page.evaluate(() => {
        Object.defineProperty(navigator, 'clipboard', {
          configurable: true,
          value: { writeText: () => new Promise(resolve => { window.finishRetry = resolve; }) },
        });
      });
      await button.press('Enter');
      await manual.focus();
      await page.evaluate(() => window.finishRetry());
      await status.getByText('Copied', { exact: true }).waitFor();
      assert.equal(await manual.isVisible(), false);
      assert(await pre.evaluate(el => el === document.activeElement));
    } finally {
      await browser.close();
    }
  });
}

const lfCommand = '\n\tkeep   \n\nend <b>文字</b> & "quotes"\n[lf_fixture] https://example.com/a\n\n' + 'long-command-'.repeat(30);
const crlfCommand = lfCommand.replaceAll('\n', '\r\n');

function toHTML(node) {
  if (node == null || node === false || node === true) return '';
  if (typeof node === 'string' || typeof node === 'number') return String(node);
  if (Array.isArray(node)) return node.map(toHTML).join('');
  if (typeof node.type === 'symbol') return toHTML(node.children);
  const props = node.props || {};
  const attrs = [];
  let inner = null;
  for (const [key, value] of Object.entries(props)) {
    if (value == null || value === false) continue;
    if (key === 'dangerouslySetInnerHTML') {
      inner = value.__html;
      continue;
    }
    const name = key === 'className' ? 'class' : key;
    attrs.push(`${name}="${String(value).replaceAll('"', '&quot;')}"`);
  }
  if (inner == null) inner = toHTML(node.children);
  return `<${node.type}${attrs.length ? ' ' + attrs.join(' ') : ''}>${inner}</${node.type}>`;
}

async function loadEditor(page) {
  await page.evaluate((fnSrc) => {
    window.toHTML = eval(`(${fnSrc})`);
    window.wp = {
      blocks: {
        registerBlockType(_name, settings) { window.capturedCommandBlock = settings; },
        getBlockType() {
          return { attributes: { environment: { enum: ['Minecraft', 'CMD', 'PowerShell', 'macOS', 'Linux', 'other'] } } };
        },
      },
      blockEditor: { useBlockProps: () => ({}) },
      components: { SelectControl() {}, TextareaControl() {} },
      element: {
        createElement(type, props, ...children) { return { type, props: props || {}, children }; },
        Fragment: Symbol.for('react.fragment'),
      },
      i18n: { __: (text) => text },
    };
  }, toHTML.toString());
  await page.addScriptTag({ path: 'blocks/command/editor.js' });
}

for (const engine of [chromium, webkit]) {
  test(`command text matches across edit, re-edit, display, and copy in ${engine.name()}`, async () => {
    const browser = await engine.launch();
    try {
      const page = await browser.newPage({ viewport: { width: 320, height: 800 }, reducedMotion: 'reduce' });
      await page.setContent('<!doctype html><html lang="ja"><body class="single lf-theme is-loaded"><textarea id="editor"></textarea></body></html>');
      const edited = await page.locator('#editor').evaluate((el, text) => {
        el.value = text;
        const idl = el.value;
        el.value = '';
        el.focus();
        document.execCommand('insertText', false, text);
        return { idl, exec: el.value };
      }, crlfCommand);
      assert.equal(edited.idl, lfCommand);
      assert.equal(edited.idl.includes('\r'), false);
      // Clipboard/editing behavior can differ across browser engines and hosts.
      // The saved and re-opened content must retain the same LF-normalized text.
      assert.equal(edited.exec.replaceAll('\r\n', '\n'), lfCommand);

      await loadEditor(page);
      const saved = await page.evaluate((fromEditor) => {
        const save = window.capturedCommandBlock.save;
        const description = '補足 <i>文字</i>\n\n"q"   ';
        const html = window.toHTML(save({ attributes: { command: fromEditor, description } }));
        const host = document.createElement('div');
        host.innerHTML = html;
        const code = host.querySelector('.lf-command__text');
        const desc = host.querySelector('.lf-command__description');
        const again = window.toHTML(save({
          attributes: { command: code.textContent, description: desc.textContent },
        }));
        const hostAgain = document.createElement('div');
        hostAgain.innerHTML = again;
        return {
          html,
          display: code.textContent,
          innerText: code.innerText,
          children: code.querySelectorAll('*').length,
          reparsed: hostAgain.querySelector('.lf-command__text').textContent,
          rawHasCR: html.includes('\r'),
          desc: desc.textContent,
          descExpected: description,
        };
      }, edited.exec);
      assert.equal(saved.children, 0);
      assert.equal(saved.reparsed, lfCommand);
      assert.equal(saved.rawHasCR, edited.exec.includes('\r'));
      assert.equal(saved.desc, saved.descExpected);
      assert.equal(saved.display, lfCommand);
      assert.equal(saved.innerText, lfCommand);
      assert.equal(saved.display.includes('\r'), false);
      assert.equal(saved.html.includes('<b>'), false);
      assert.equal(saved.html.includes('[lf_fixture]'), false);

      await page.setContent(`<!doctype html><html lang="ja"><body class="single lf-theme is-loaded">
        <main class="m3-article__body">
          <div class="wp-block-luna-frontier-command lf-command" id="a">
            <div class="lf-command__header">
              <button class="lf-command__copy" type="button" data-copied="Copied A" data-copy-failed="Failed A" hidden>Copy A</button>
            </div>
            <div class="lf-command__status" role="status" aria-atomic="true"></div>
            ${saved.html.match(/<pre class="lf-command__body">[\s\S]*<\/pre>/)[0]}
          </div>
          <pre class="wp-block-code"><code>${'core-code-'.repeat(30)} &lt;b&gt; [gallery]</code></pre>
        </main></body></html>`);
      await page.addStyleTag({ path: 'dist/css/style.css' });
      await page.addStyleTag({ path: 'dist/css/luna-style.css' });
      await page.addStyleTag({ path: 'blocks/command/style.css' });
      const layout = await page.evaluate(() => {
        const pre = document.querySelector('#a pre');
        const core = document.querySelector('.wp-block-code');
        return {
          display: document.querySelector('#a code').textContent,
          innerText: document.querySelector('#a code').innerText,
          children: document.querySelectorAll('#a code *').length,
          coreChildren: core.querySelectorAll('b').length,
          preScroll: pre.scrollWidth > pre.clientWidth,
          coreScroll: core.scrollWidth > core.clientWidth,
          docScrollWidth: document.documentElement.scrollWidth,
        };
      });
      assert.equal(layout.display, lfCommand);
      assert.equal(layout.innerText, lfCommand);
      assert.equal(layout.children, 0);
      assert.equal(layout.coreChildren, 0);
      assert.equal(layout.preScroll, true);
      assert.equal(layout.coreScroll, true);
      assert.equal(layout.docScrollWidth, 320);

      await page.evaluate(() => {
        Object.defineProperty(navigator, 'clipboard', {
          configurable: true,
          value: { writeText: async (text) => { window.copied = text; } },
        });
      });
      await page.addScriptTag({ path: 'blocks/command/view.js' });
      await page.locator('#a button').click();
      await page.locator('#a .lf-command__status').getByText('Copied A', { exact: true }).waitFor();
      assert.equal(await page.evaluate(() => window.copied), lfCommand);

      await page.evaluate(() => {
        navigator.clipboard.writeText = async () => { throw new DOMException('Denied', 'NotAllowedError'); };
      });
      await page.locator('#a button').press('Enter');
      const manual = page.locator('#a textarea');
      await manual.waitFor();
      assert.equal(await manual.inputValue(), lfCommand);
      assert.equal(await manual.evaluate((el) => el.readOnly && el.value.slice(el.selectionStart, el.selectionEnd) === el.value), true);
    } finally {
      await browser.close();
    }
  });

  test(`delayed clipboard results stay on the block that was clicked in ${engine.name()}`, async () => {
    const browser = await engine.launch();
    try {
      const page = await browser.newPage({ viewport: { width: 320, height: 800 }, reducedMotion: 'reduce' });
      const textA = 'alpha-command\nline   \n';
      const textB = 'beta-command-only';
      await page.setContent(`<!doctype html><body>
        ${commandBlock(textA, 'Linux').replace('class="wp-block-luna-frontier-command lf-command"', 'id="a" class="wp-block-luna-frontier-command lf-command"').replace('data-copied="Copied"', 'data-copied="Copied A"').replace('data-copy-failed="Copy failed. Copy the selected text manually."', 'data-copy-failed="Failed A"').replace('>Copy command<', '>Copy A<')}
        ${commandBlock(textB, 'CMD').replace('class="wp-block-luna-frontier-command lf-command"', 'id="b" class="wp-block-luna-frontier-command lf-command"').replace('data-copied="Copied"', 'data-copied="Copied B"').replace('data-copy-failed="Copy failed. Copy the selected text manually."', 'data-copy-failed="Failed B"').replace('>Copy command<', '>Copy B<')}
      </body></html>`);
      await page.addScriptTag({ path: 'blocks/command/view.js' });
      const observed = await page.evaluate(async () => {
        const pending = [];
        Object.defineProperty(navigator, 'clipboard', {
          configurable: true,
          value: {
            writeText(text) {
              return new Promise((resolve, reject) => pending.push({ text, resolve, reject }));
            },
          },
        });
        const buttonA = document.querySelector('#a button');
        const buttonB = document.querySelector('#b button');
        buttonA.click();
        buttonB.click();
        buttonA.click();
        buttonA.focus();
        const writes = pending.map((item) => item.text);
        pending[1].resolve();
        await new Promise((resolve) => setTimeout(resolve, 0));
        const afterB = {
          statusA: document.querySelector('#a .lf-command__status').textContent,
          statusB: document.querySelector('#b .lf-command__status').textContent,
          manuals: [...document.querySelectorAll('.lf-command textarea')].map((el) => el.closest('.lf-command').id),
        };
        pending[0].reject(new DOMException('Denied', 'NotAllowedError'));
        await new Promise((resolve) => setTimeout(resolve, 0));
        const manualA = document.querySelector('#a textarea');
        return {
          writes,
          afterB,
          afterLateA: {
            statusA: document.querySelector('#a .lf-command__status').textContent,
            statusB: document.querySelector('#b .lf-command__status').textContent,
            preBHidden: document.querySelector('#b pre').hidden,
            manuals: [...document.querySelectorAll('.lf-command textarea')].map((el) => ({
              id: el.closest('.lf-command').id,
              value: el.value,
              hidden: el.hidden,
            })),
            selectedA: manualA ? manualA.value.slice(manualA.selectionStart, manualA.selectionEnd) : null,
          },
        };
      });
      assert.deepEqual(observed.writes, [textA, textB]);
      assert.equal(observed.afterB.statusA, '');
      assert.equal(observed.afterB.statusB, 'Copied B');
      assert.deepEqual(observed.afterB.manuals, []);
      assert.equal(observed.afterLateA.statusA, 'Failed A');
      assert.equal(observed.afterLateA.statusB, 'Copied B');
      assert.equal(observed.afterLateA.preBHidden, false);
      assert.deepEqual(observed.afterLateA.manuals, [{ id: 'a', value: textA, hidden: false }]);
      assert.equal(observed.afterLateA.selectedA, textA);
    } finally {
      await browser.close();
    }
  });

  test(`a late failure does not take focus from another command block in ${engine.name()}`, async () => {
    const browser = await engine.launch();
    try {
      const page = await browser.newPage({ viewport: { width: 320, height: 800 }, reducedMotion: 'reduce' });
      await page.setContent(`<!doctype html><body>
        ${commandBlock('alpha-command', 'Linux').replace('class="wp-block-luna-frontier-command lf-command"', 'id="a" class="wp-block-luna-frontier-command lf-command"').replace('>Copy command<', '>Copy A<')}
        ${commandBlock('beta-command', 'CMD').replace('class="wp-block-luna-frontier-command lf-command"', 'id="b" class="wp-block-luna-frontier-command lf-command"').replace('>Copy command<', '>Copy B<')}
      </body></html>`);
      await page.addScriptTag({ path: 'blocks/command/view.js' });
      const focus = await page.evaluate(async () => {
        const pending = [];
        Object.defineProperty(navigator, 'clipboard', {
          configurable: true,
          value: {
            writeText(text) {
              return new Promise((resolve, reject) => pending.push({ text, resolve, reject }));
            },
          },
        });
        document.querySelector('#a button').click();
        document.querySelector('#b button').click();
        document.querySelector('#b button').focus();
        pending[0].reject(new DOMException('Denied', 'NotAllowedError'));
        await new Promise((resolve) => setTimeout(resolve, 0));
        return {
          blockId: document.activeElement?.closest('.lf-command')?.id || null,
          statusB: document.querySelector('#b .lf-command__status').textContent,
          manualB: document.querySelectorAll('#b textarea').length,
        };
      });
      assert.equal(focus.statusB, '');
      assert.equal(focus.manualB, 0);
      assert.equal(focus.blockId, 'b', 'late failure of A moved focus off B');
    } finally {
      await browser.close();
    }
  });
}
