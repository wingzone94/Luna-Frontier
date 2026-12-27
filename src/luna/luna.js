/**
 * Luna Frontier 2.0 / SkyAlow — entry point
 *
 * 方針（指示書 §16）:
 * - JavaScript は Progressive Enhancement 専用。
 * - 本文・固定ページ・ナビゲーション・パンくず・基本検索は JS なしで成立させる。
 * - Node 1.x 由来の main.js を置き換えず、2.0 固有の差分だけを足す。
 *
 * CSS は独立した Vite entry（src/styles/luna.css）として出力し、ここからは import
 * しない。JS が失敗してもスタイルは適用される状態を保つため。
 */

const TABLET_PC_CLASS = 'lf-tablet-pc';

/**
 * Self-contained tablet-PC check so dist/js/luna.js keeps zero chunk imports
 * and runs cleanly as a classic script in tests and standalone templates.
 */
function detectTabletDevice() {
  if (typeof navigator === 'undefined') return false;
  const ua = navigator.userAgent || '';
  const platform = navigator.platform || '';
  const maxTouchPoints = Number(navigator.maxTouchPoints || 0);
  const phoneUa = /iPhone|iPod|Windows Phone/i.test(ua) || (/Android/i.test(ua) && /Mobile/i.test(ua));
  if (phoneUa) return false;

  const isTabletIdentity =
    /iPad/i.test(ua)
    || (platform === 'MacIntel' && maxTouchPoints > 1)
    || (/Macintosh/i.test(ua) && maxTouchPoints >= 2)
    || (/Android/i.test(ua) && !/Mobile/i.test(ua))
    || (/Windows/i.test(ua) && maxTouchPoints > 0)
    || /Tablet|Silk|Kindle|PlayBook/i.test(ua);

  if (isTabletIdentity) return true;

  const matchSafe = (q) => (typeof window !== 'undefined' && typeof window.matchMedia === 'function' ? window.matchMedia(q).matches : false);
  return maxTouchPoints > 0 && matchSafe('(min-width: 768px)') && matchSafe('(pointer: coarse)');
}

function isTabletPcMode() {
  if (typeof document === 'undefined') return false;
  const root = document.documentElement;
  if (root.classList.contains(TABLET_PC_CLASS)) return true;
  if (root.dataset.viewMode === 'mobile') return false;
  return detectTabletDevice();
}

function syncTabletPcClass() {
  if (typeof document === 'undefined') return false;
  const root = document.documentElement;
  const active = root.dataset.viewMode !== 'mobile' && detectTabletDevice();
  root.classList.toggle(TABLET_PC_CLASS, active);
  return active;
}

import { setupTableGuides } from './table-guides';

/**
 * 脚注を Reading Aside（右カラム）へ移す。
 *
 * 脚注は Node 由来の the_content フィルタ（優先度 999）で本文末に追加するため、
 * Reading Aside を描画する時点ではまだ存在しない。サーバー側で右カラムへ
 * 差し込むことができないので、描画後に DOM を移動する。
 *
 * - 2 カラムが成立する幅（>=1024px）でだけ移動する。
 * - 移動できない／JS が動かない場合は本文末に残るだけで、脚注は問題なく読める。
 * - innerHTML で作り直さず要素そのものを移すので、既存スクリプトが張った
 *   イベントリスナー（番号タブ・説明トグル）はそのまま生き残る。
 */
function setupFootnoteRelocation() {
  const aside = document.querySelector('.lf-reading-aside');
  const footnotes = document.querySelector('.node-footnotes');

  if (!aside || !footnotes) return;

  // 元の位置を覚えておき、狭い画面へ戻したときに復帰できるようにする。
  const anchor = document.createComment('luna-frontier:footnotes');
  footnotes.parentNode.insertBefore(anchor, footnotes);

  const block = document.createElement('div');
  block.className = 'lf-aside-block lf-aside-block--footnotes';

  const media = window.matchMedia('(min-width: 1024px)');
  const isDesktop = () => media.matches || isTabletPcMode();

  const apply = () => {
    if (isDesktop()) {
      if (footnotes.parentNode === block) return;
      block.appendChild(footnotes);
      aside.appendChild(block);
    } else {
      if (footnotes.parentNode !== block) return;
      anchor.parentNode.insertBefore(footnotes, anchor.nextSibling);
      block.remove();
    }
  };

  apply();

  if (typeof media.addEventListener === 'function') {
    media.addEventListener('change', apply);
  }
}

/**
 * 記事タイトルが枠に収まらないカードを自動で詰める。
 *
 * 背景: HEADLINE カードのタイトルは Node 由来 CSS が -webkit-line-clamp で 3 行に
 * 制限しているが、Chromium が display: -webkit-box を blockify するため
 * clamp が効かず、overflow: hidden だけが残って文字の途中で切れていた。
 *
 * ここでは「少し詰めれば収まるものは詰める」を段階的に試し、
 * それでも収まらないものだけ末尾を省略する。
 *   1. 字送りと文字サイズをわずかに詰める（3 段階）
 *   2. それでも溢れるなら二分探索で切り詰めて … を付ける
 *
 * JS が動かない場合は CSS 側の max-height + 下端のぼかしが受け止めるので、
 * 文字が中途半端に切れた見た目にはならない。
 */
/*
 * 対象は「一覧に並ぶ記事タイトル」。ページ種別を問わず同じ処理を当てる
 * （index / archive のリスト・グリッド / 検索結果 / 関連記事 / HEADLINE）。
 * 実際に溢れている要素にしか手を入れないので、対象を広めに取っても副作用はない。
 * 見出し・目次・アーカイブヘッダーなど「一覧のカードではないもの」は含めない。
 */
const TITLE_SELECTOR = [
  '.m3-card__title',
  '.c-card__title',
  '.c-headline-card__title',
  '.m3-headline-card__title',
  '.m3-related-card__title',
  '.m3-game-card__title',
].join(', ');

// [font-size 倍率, letter-spacing]（大・中・小の段階式、字間は詰めない）
const FIT_STEPS = [
  [1, null],
  [0.92, null],
  [0.84, null],
];

function overflows(el) {
  return el.scrollHeight - el.clientHeight > 1;
}

function applyStep(el, step) {
  const [scale, tracking] = FIT_STEPS[step];
  if (step === 0) {
    el.style.removeProperty('--lf-title-fit');
    el.style.removeProperty('--lf-title-tracking');
    el.classList.remove('lf-title-fit');
    return;
  }
  el.classList.add('lf-title-fit');
  el.style.setProperty('--lf-title-fit', String(scale));
  if (tracking) el.style.setProperty('--lf-title-tracking', tracking);
}

/*
 * タイトルの文字を持つ要素。カードによっては <h3><a>タイトル</a></h3> の形なので、
 * h3 の textContent を書き換えるとリンクごと壊れる。必ず内側の要素を触る。
 * 溢れているかどうかの判定は、高さを持つ外側（h3）で行う。
 */
function textHostOf(el) {
  return el.querySelector('a') || el;
}

const TITLE_WORD_SEGMENTER = typeof Intl.Segmenter === 'function'
  ? new Intl.Segmenter(document.documentElement.lang || undefined, { granularity: 'word' })
  : null;

function truncate(el) {
  const host = textHostOf(el);
  const full = el.dataset.lfTitle;
  const ends = TITLE_WORD_SEGMENTER
    ? Array.from(TITLE_WORD_SEGMENTER.segment(full))
      .filter(({ isWordLike, segment }) => isWordLike || /[。！？!?）」』]$/u.test(segment))
      .map(({ index, segment }) => index + segment.length)
    : Array.from(full.matchAll(/\S+(?=\s)/gu), match => match.index + match[0].length);
  let lo = 0;
  let hi = ends[ends.length - 1] === full.length ? ends.length - 1 : ends.length;

  // 収まる最後の単語境界を二分探索する。
  while (lo < hi) {
    const mid = Math.ceil((lo + hi) / 2);
    host.textContent = full.slice(0, ends[mid - 1]) + '…';
    if (overflows(el)) hi = mid - 1;
    else lo = mid;
  }

  host.textContent = lo > 0 ? full.slice(0, ends[lo - 1]) + '…' : full;
  el.classList.add('lf-title-truncated');
  el.title = full;
}

/*
 * タイトルの箱が 2 行ぶんも無いときは、レイアウト側の都合で潰れている
 * （flex の縮小など）。ここで切り詰めても読めるものにはならず、
 * 元の文字列を壊すだけなので何もしない。
 */
function isCollapsed(el) {
  const lh = parseFloat(getComputedStyle(el).lineHeight);
  if (!Number.isFinite(lh) || lh <= 0) return false;
  return el.clientHeight < lh * 1.5;
}

// Native auto-phrase can still split a noun or leave a particle at the start of a line.
// Add optional breaks without changing textContent, links, or authored inline markup.
function markJapanesePhrases(root) {
  if (!TITLE_WORD_SEGMENTER) return;
  const targets = root.querySelectorAll([
    '.lf-article-header__title', '.m3-article__body :is(h1,h2,h3,h4,h5,h6)',
    '.m3-card__title a', '.lf-home-story h3', '.lf-hero-slide__title-link',
    '.lf-hero-thumb__label', '.lf-toc__link', '.m3-toc-link', '.m3-elevated-nav-card__title',
  ].join(','));
  targets.forEach(el => {
    if (!el.matches(':lang(ja)') || el.querySelector('wbr') || el.closest('pre, code, [contenteditable]')) return;
    for (const node of Array.from(el.childNodes)) {
      if (node.nodeType !== Node.TEXT_NODE || !/[ぁ-んァ-ヶ一-龠]/u.test(node.data)) continue;
      const parts = document.createDocumentFragment();
      let phrase = '';
      for (const { segment, isWordLike } of TITLE_WORD_SEGMENTER.segment(node.data)) {
        const attached = /^(?:の|が|を|に|で|と|は|も|へ|や|から|まで|より|です|ます|する|した)$/u.test(segment);
        const compound = (/[ァ-ヶー]$/u.test(phrase) && /^[ァ-ヶー]/u.test(segment))
          || (/[0-9０-９]$/u.test(phrase) && /^[年月日時分秒件回人万億円]/u.test(segment));
        if (isWordLike && phrase.trim() && !attached && !compound && !/[「『（【]$/u.test(phrase)) {
          parts.append(phrase, document.createElement('wbr'));
          phrase = '';
        }
        phrase += segment;
      }
      parts.append(phrase);
      node.replaceWith(parts);
      el.classList.add('lf-phrase-text');
    }
  });
}

function fitTitle(el) {
  const host = textHostOf(el);
  if (!el.dataset.lfTitle) el.dataset.lfTitle = host.textContent.trim();
  if (host.classList.contains('lf-phrase-text') && getComputedStyle(el).overflow === 'visible') return;

  // 毎回まっさらな状態から測り直す（リサイズで枠が広がった場合に戻せるように）
  host.textContent = el.dataset.lfTitle;
  el.classList.remove('lf-title-truncated');
  el.removeAttribute('title');
  applyStep(el, 0);

  if (getComputedStyle(el).overflow === 'visible' || !overflows(el) || isCollapsed(el)) return;

  for (let step = 1; step < FIT_STEPS.length; step += 1) {
    applyStep(el, step);
    if (!overflows(el)) return;
  }

  /*
   * 詰めても収まらなかった場合。
   * どのみち省略するなら、縮めたままだとカード間で文字サイズが不揃いになるだけなので
   * 通常サイズへ戻してから切る。詰めるのは「詰めれば切らずに済む」ときだけにする。
   */
  applyStep(el, 0);
  truncate(el);
}

function setupTitleAutoFit() {
  const titles = document.querySelectorAll(TITLE_SELECTOR);
  if (!titles.length) return;

  const run = () => titles.forEach(fitTitle);

  // Web フォント適用前に測ると行数がずれるので、読み込み完了後にもう一度測る。
  run();
  if (document.fonts && document.fonts.ready) {
    document.fonts.ready.then(run).catch(() => {});
  }

  let timer = 0;
  window.addEventListener('resize', () => {
    clearTimeout(timer);
    timer = window.setTimeout(run, 150);
  });

  // Text-size changes can activate container reflow without a viewport resize.
  if (typeof ResizeObserver !== 'undefined') {
    let frame = 0;
    const observer = new ResizeObserver(() => {
      if (frame) return;
      frame = requestAnimationFrame(() => {
        frame = 0;
        run();
      });
    });
    titles.forEach(title => observer.observe(title));
  }
}

const ARTICLE_HEADING_SELECTOR = 'h2, h3, h4, h5, h6';
const HEADING_EXCLUDE_SELECTOR = [
  '#m3-sticky-toc',
  '#m3-inline-toc',
  '#comments',
  '#comments-section',
  '.m3-post-comment-toc',
  '.m3-blogcard',
  '.m3-card',
  '.c-card',
  '.lf-reading-aside',
].join(', ');

const DESKTOP_TOC_MEDIA = '(min-width: 1024px)';
const ASIDE_TOC_FLASH_MS = 1400;

function isSinglePostView() {
  return document.body.classList.contains('single')
    || document.body.classList.contains('single-post');
}

function tocId(link) {
  if (!link.getAttribute('href')?.startsWith('#')) return '';
  try { return decodeURIComponent(link.hash.slice(1)); }
  catch { return ''; }
}

function findAsideTocLink(targetId) {
  if (!targetId) return null;

  return Array.from(document.querySelectorAll('.lf-aside-block--toc .lf-toc__link')).find((link) => {
    const href = link.getAttribute('href') || '';
    return href === `#${targetId}` || tocId(link) === targetId;
  }) || null;
}

function revealAsideTocForHeading(heading) {
  const tocBlock = document.querySelector('.lf-aside-block--toc');
  if (!tocBlock) return;

  tocBlock.classList.add('is-lf-revealed');

  document.querySelectorAll('.lf-aside-block--toc .lf-toc__link').forEach((tocLink) => {
    tocLink.classList.remove('is-current', 'lf-toc__link--flash');
    tocLink.removeAttribute('aria-current');
  });

  const link = findAsideTocLink(heading?.id);
  if (!link) return;

  link.classList.add('is-current', 'lf-toc__link--flash');
  link.setAttribute('aria-current', 'location');

  const linkRect = link.getBoundingClientRect();
  const blockRect = tocBlock.getBoundingClientRect();
  tocBlock.scrollTop += linkRect.top - blockRect.top - (blockRect.height / 2) + (linkRect.height / 2);

  window.clearTimeout(Number(link.dataset.lfTocFlashTimer || 0));
  const timer = window.setTimeout(() => {
    link.classList.remove('lf-toc__link--flash');
    delete link.dataset.lfTocFlashTimer;
  }, ASIDE_TOC_FLASH_MS);
  link.dataset.lfTocFlashTimer = String(timer);
}

/* ---------------------------------------------------------------------
 * 目次の縦ライン
 *
 * 項目ごとの border を出し入れすると、現在地が移るたびに線が消えて別の
 * 場所に現れる。1 本のマーカーを滑り下ろす形に変え、移動中だけ薄くする。
 * 位置と高さは CSS 変数で渡す（描画は _article-layout.css の .lf-toc::after）。
 * --------------------------------------------------------------------- */
function moveTocMarker(list, link) {
  if (!list) return;

  if (!link) {
    list.style.setProperty('--lf-toc-marker-opacity', '0');
    return;
  }

  const top = link.offsetTop;
  const height = link.offsetHeight;
  const previous = list.dataset.lfMarkerTop;

  list.style.setProperty('--lf-toc-marker-top', `${top}px`);
  list.style.setProperty('--lf-toc-marker-height', `${height}px`);

  // 初回は移動が無いので、そのまま出す。
  if (previous === undefined) {
    list.style.setProperty('--lf-toc-marker-opacity', '1');
    list.dataset.lfMarkerTop = String(top);
    return;
  }

  if (previous !== String(top)) {
    // 一度薄くしてから戻す。位置の遷移と同じ長さなので、滑りながら
    // 消えて、着く頃に戻って見える。
    list.style.setProperty('--lf-toc-marker-opacity', '0.35');
    window.clearTimeout(Number(list.dataset.lfMarkerTimer || 0));
    const timer = window.setTimeout(() => {
      list.style.setProperty('--lf-toc-marker-opacity', '1');
      delete list.dataset.lfMarkerTimer;
    }, 60);
    list.dataset.lfMarkerTimer = String(timer);
  } else {
    list.style.setProperty('--lf-toc-marker-opacity', '1');
  }

  list.dataset.lfMarkerTop = String(top);
}

function markCurrentTocLink(list, targetId) {
  if (!list) return null;

  let current = null;
  list.querySelectorAll('.lf-toc__link').forEach((link) => {
    const isCurrent = tocId(link) === targetId;
    link.classList.toggle('is-current', isCurrent);
    if (isCurrent) {
      link.setAttribute('aria-current', 'location');
      current = link;
    } else {
      link.removeAttribute('aria-current');
    }
  });

  moveTocMarker(list, current);
  return current;
}

/* ---------------------------------------------------------------------
 * 見出し横の目次（PC）
 *
 * 右カラムの Contents は記事の先頭で止まるので、下の方を読んでいるときに
 * 全体のどこにいるか確かめるには視線を大きく戻す必要があった。
 * 見出しにカーソルを乗せているあいだ、同じ目次をその行の真横に出す。
 * --------------------------------------------------------------------- */
const HEADING_TOC_MIN_WIDTH = 260;
const HEADING_TOC_GAP = 24;
const HEADING_TOC_CLOSE_MS = 220;

function buildHeadingTocPanel(sourceToc) {
  const panel = document.createElement('div');
  panel.className = 'lf-heading-toc';
  panel.hidden = false;

  const title = document.createElement('p');
  title.className = 'lf-heading-toc__title lf-system-label';
  title.textContent = 'Contents';
  panel.append(title);

  const list = sourceToc.cloneNode(true);
  // 複製なので、元の目次と id / 現在地の状態を共有しない。
  list.querySelectorAll('[id]').forEach((node) => node.removeAttribute('id'));
  list.querySelectorAll('.lf-toc__link').forEach((link) => {
    link.classList.remove('is-current', 'lf-toc__link--flash');
    link.removeAttribute('aria-current');
  });
  panel.append(list);

  return { panel, list };
}

function setupHeadingTocAccess() {
  if (!isSinglePostView()) return;

  const article = document.querySelector('.m3-article__body');
  const sourceToc = document.querySelector('.lf-aside-block--toc .lf-toc');
  if (!article) return;

  const media = window.matchMedia(DESKTOP_TOC_MEDIA);
  const finePointer = window.matchMedia('(hover: hover) and (pointer: fine)');

  const headingFromEvent = (event) => {
    if (!media.matches && !isTabletPcMode()) return null;

    const heading = event.target.closest(ARTICLE_HEADING_SELECTOR);
    if (!heading || !article.contains(heading) || heading.closest(HEADING_EXCLUDE_SELECTOR)) return null;

    return heading;
  };

  // ダブルクリックは従来どおり右カラムの目次を光らせる（タッチでも効く）。
  article.addEventListener('dblclick', (event) => {
    const heading = headingFromEvent(event);
    if (!heading) return;

    event.preventDefault();
    revealAsideTocForHeading(heading);
  });

  if (!sourceToc || !sourceToc.querySelector('.lf-toc__link')) return;

  const { panel, list } = buildHeadingTocPanel(sourceToc);
  // 見出しの座標を基準に置くので、position: relative な祖先へ入れる。
  const host = article.offsetParent instanceof HTMLElement ? article.offsetParent : document.body;
  if (getComputedStyle(host).position === 'static') host.style.position = 'relative';
  host.append(panel);

  let closeTimer = 0;
  let openFor = null;

  // 出す場所は右カラムと同じ帯なので、開いているあいだは右カラムの
  // Contents を退かせる。同じ目次が 2 つ重なって見えるのを避ける。
  const asideBlock = document.querySelector('.lf-aside-block--toc');

  const close = () => {
    panel.classList.remove('is-open');
    asideBlock?.classList.remove('is-lf-toc-relocated');
    openFor = null;
  };

  const scheduleClose = () => {
    window.clearTimeout(closeTimer);
    closeTimer = window.setTimeout(close, HEADING_TOC_CLOSE_MS);
  };

  const open = (heading) => {
    window.clearTimeout(closeTimer);
    if (openFor === heading) return;

    const hostRect = host.getBoundingClientRect();
    const headingRect = heading.getBoundingClientRect();

    /*
     * 本文の右隣に置く。右に入りきらない画面では本文の左隣へ回し、
     * どちらも足りなければ出さない（本文の上に被せて読書を邪魔しない）。
     */
    const articleRect = article.getBoundingClientRect();
    const spaceRight = window.innerWidth - articleRect.right - HEADING_TOC_GAP;
    const spaceLeft = articleRect.left - HEADING_TOC_GAP;

    let width;
    let left;
    if (spaceRight >= HEADING_TOC_MIN_WIDTH) {
      width = Math.min(320, spaceRight - 8);
      left = articleRect.right + HEADING_TOC_GAP - hostRect.left;
    } else if (spaceLeft >= HEADING_TOC_MIN_WIDTH) {
      width = Math.min(320, spaceLeft - 8);
      left = articleRect.left - HEADING_TOC_GAP - width - hostRect.left;
    } else {
      close();
      return;
    }

    panel.style.setProperty('--lf-heading-toc-width', `${Math.round(width)}px`);
    panel.style.setProperty('--lf-heading-toc-left', `${Math.round(left)}px`);
    // 見出しの上端に揃える。scrollY を足すのは host が通常フローにあるため。
    panel.style.setProperty('--lf-heading-toc-top', `${Math.round(headingRect.top - hostRect.top)}px`);

    markCurrentTocLink(list, heading.id);
    panel.classList.add('is-open');
    // パネルが右カラムに重なるときだけ退かせる（左に出た場合は重ならない）。
    const overlapsAside = Boolean(asideBlock)
      && left + width > asideBlock.getBoundingClientRect().left - hostRect.left;
    asideBlock?.classList.toggle('is-lf-toc-relocated', overlapsAside);
    openFor = heading;
  };

  if (finePointer.matches) {
    article.addEventListener('mouseover', (event) => {
      const heading = headingFromEvent(event);
      if (!heading || heading.contains(event.relatedTarget)) return;

      heading.classList.add('is-lf-toc-anchor');
      open(heading);
    });

    article.addEventListener('mouseout', (event) => {
      const heading = headingFromEvent(event);
      if (!heading || heading.contains(event.relatedTarget)) return;
      if (panel.contains(event.relatedTarget)) return;

      scheduleClose();
    });

    // パネルへカーソルが移ったら閉じない。目次を辿れるようにする。
    panel.addEventListener('mouseenter', () => window.clearTimeout(closeTimer));
    panel.addEventListener('mouseleave', scheduleClose);
  }

  // スクロールで位置が合わなくなるので、そのときは畳む。
  window.addEventListener('scroll', () => {
    if (openFor) close();
  }, { passive: true });

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && openFor) close();
  });
}

/* ---------------------------------------------------------------------
 * 右カラム目次の現在地を、読んでいる見出しに合わせて動かす。
 * 縦ラインはここから moveTocMarker() 経由で滑る。
 * --------------------------------------------------------------------- */
function setupAsideTocProgress() {
  if (!isSinglePostView()) return;

  const list = document.querySelector('.lf-aside-block--toc .lf-toc');
  const article = document.querySelector('.m3-article__body');
  if (!list || !article) return;

  const headings = Array.from(list.querySelectorAll('.lf-toc__link'))
    .map((link) => ({ link, heading: document.getElementById(tocId(link)) }))
    .filter((entry) => entry.heading);

  if (!headings.length) return;

  let frame = 0;
  const update = () => {
    frame = 0;
    // 画面の上 1/3 を通過した最後の見出しを現在地とする。
    const marker = window.innerHeight / 3;
    let current = headings[0];
    for (const entry of headings) {
      if (entry.heading.getBoundingClientRect().top <= marker) current = entry;
    }
    const maxScroll = Math.max(0, document.documentElement.scrollHeight - window.innerHeight);
    if (window.scrollY >= maxScroll - 2 && location.hash.length > 1) {
      let hashId = '';
      try {
        hashId = decodeURIComponent(location.hash.slice(1));
      } catch {
        hashId = '';
      }
      const hashed = headings.find((entry) => entry.heading.id === hashId);
      if (hashed && hashed.heading.getBoundingClientRect().top > marker) current = hashed;
    }
    markCurrentTocLink(list, current.heading.id);
  };

  const schedule = () => {
    if (!frame) frame = window.requestAnimationFrame(update);
  };

  window.addEventListener('scroll', schedule, { passive: true });
  window.addEventListener('resize', schedule, { passive: true });
  update();
}

/**
 * 人気記事の集計期間を、ページ全体を再読み込みせずに切り替える。
 * JS が無効・通信失敗の場合は、通常のリンク遷移へフォールバックする。
 */
function setupHomePopularPeriod() {
  const home = document.querySelector('.lf-home');
  if (!home) return;

  let request;

  const replacePopular = async (url, { push = false, focus = false } = {}) => {
    const nextUrl = new URL(url, window.location.href);
    nextUrl.hash = '';
    request?.abort();
    const controller = new AbortController();
    request = controller;
    const current = home.querySelector('#popular');
    if (!current) return;

    current.setAttribute('aria-busy', 'true');
    try {
      const response = await fetch(nextUrl, {
        cache: 'no-store',
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'fetch' },
        signal: controller.signal,
      });
      if (!response.ok) throw new Error('Popular request failed');
      const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
      const next = doc.querySelector('#popular');
      if (!next) throw new Error('Popular markup missing');

      current.replaceWith(next);
      if (push) {
        window.history.pushState({ lfPeriod: nextUrl.searchParams.get('lf_period') }, '', nextUrl.pathname + nextUrl.search);
      }

      const period = nextUrl.searchParams.get('lf_period') || '7';
      home.querySelectorAll('.lf-home__filters a').forEach((link) => {
        const linkUrl = new URL(link.href, window.location.href);
        if (linkUrl.origin !== window.location.origin) return;
        linkUrl.searchParams.set('lf_period', period);
        link.href = linkUrl.pathname + linkUrl.search + linkUrl.hash;
      });

      if (focus) {
        next.querySelector('.lf-home__period a[aria-current]')?.focus({ preventScroll: true });
      }
    } catch (error) {
      if (error.name !== 'AbortError') {
        window.location.assign(nextUrl.href + '#popular');
      }
    } finally {
      if (request === controller) {
        current.removeAttribute('aria-busy');
        request = undefined;
      }
    }
  };

  home.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    const link = target?.closest('.lf-home__period a');
    if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    replacePopular(link.href, { push: true, focus: true });
  });

  window.addEventListener('popstate', () => {
    replacePopular(window.location.href, { push: false, focus: false });
  });
}

function setupCalendarMonth() {
  const form = document.querySelector('.lf-home__calendar-form');
  if (!form) return;
  const select = form.querySelector('select');
  const panel = form.closest('.lf-home__calendar');
  let request;
  form.classList.add('is-enhanced');
  select.addEventListener('change', async () => {
    request?.abort();
    const controller = new AbortController();
    request = controller;
    const url = new URL(form.action);
    new FormData(form).forEach((value, key) => url.searchParams.set(key, value));
    panel.setAttribute('aria-busy', 'true');
    try {
      const response = await fetch(url, { signal: controller.signal });
      if (!response.ok) throw new Error('Calendar request failed');
      const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
      for (const selector of ['#wp-calendar', '.wp-calendar-nav']) {
        const next = doc.querySelector(selector);
        const current = panel.querySelector(selector);
        if (!next || !current) throw new Error('Calendar markup missing');
        current.replaceWith(next);
      }
    } catch (error) {
      if (error.name !== 'AbortError') form.submit();
    } finally {
      if (request === controller) panel.removeAttribute('aria-busy');
    }
  });
}

function setupTopicScrollHint() {
  const shelves = document.querySelectorAll('.lf-topic-nav__features, .lf-topic-nav__list');
  shelves.forEach(shelf => {
    const update = () => {
      const hasMore = Math.abs(shelf.scrollLeft) + shelf.clientWidth < shelf.scrollWidth - 1;
      shelf.toggleAttribute('data-lf-scroll-more', hasMore);
    };
    update();
    shelf.addEventListener('scroll', update, { passive: true });
    const resize = new ResizeObserver(update);
    resize.observe(shelf);
    for (const item of shelf.children) resize.observe(item);
  });
}

function init() {
  syncTabletPcClass();
  setupTopicScrollHint();
  const headerSearch = document.getElementById('m3-search-input');
  if (headerSearch) {
    headerSearch.placeholder = 'キーワードで検索';
    headerSearch.setAttribute('aria-label', 'キーワードで検索');
  }
  // The all-articles list uses the parent card typography without Luna auto-fit.
  if (document.body.classList.contains('lf-legacy-archive')) return;
  setupHomePopularPeriod();
  setupCalendarMonth();
  setupFootnoteRelocation();
  setupTableGuides();
  setupTitleAutoFit();
  setupHeadingTocAccess();
  setupAsideTocProgress();
  markJapanesePhrases(document);
  document.querySelectorAll('.m3-post-grid__container').forEach(grid => {
    new MutationObserver(records => {
      for (const record of records) {
        record.addedNodes.forEach(node => {
          if (node.nodeType === Node.ELEMENT_NODE) markJapanesePhrases(node);
        });
      }
    }).observe(grid, { childList: true });
  });
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', init, { once: true });
} else {
  init();
}

export {};
