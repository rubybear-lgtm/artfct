// Wrapped by review_frame.rs in a function that receives APP_ORIGIN.
/* global APP_ORIGIN */
'use strict';

// Highlights quoted text and reports what the reader selects (RUB-718).
if (window.parent === window) {
    return;
}

var MAX_QUOTE = 1000;
var MAX_CONTEXT = 64;
var MAX_QUOTES = 200;
var HIGHLIGHT = 'artfct-review';
var wanted = [];
var selectionTimer = null;
var paintTimer = null;

function send(message) {
    try {
        window.parent.postMessage(message, APP_ORIGIN);
    } catch {
        // The parent is gone.
    }
}

function collapse(text) {
    return text.replace(/\s+/g, ' ').trim();
}

// Matching ignores all whitespace, so line breaks between blocks and source
// indentation never decide whether a quote is found.
function strip(text) {
    return typeof text === 'string' ? text.replace(/\s+/g, '') : '';
}

function indexPage() {
    var index = { text: '', nodes: [], offsets: [] };
    var chars = [];
    var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);

    for (var node = walker.nextNode(); node; node = walker.nextNode()) {
        var parent = node.parentElement;

        if (parent && parent.closest('script,style,noscript,template')) {
            continue;
        }

        var data = node.data;

        for (var i = 0; i < data.length; i++) {
            if (/\s/.test(data[i])) {
                continue;
            }

            chars.push(data[i]);
            index.nodes.push(node);
            index.offsets.push(i);
        }
    }

    index.text = chars.join('');

    return index;
}

// The occurrence whose surroundings agree best with the stored context.
function find(index, item) {
    var needle = strip(item.quote);

    if (!needle) {
        return null;
    }

    var prefix = strip(item.prefix);
    var suffix = strip(item.suffix);
    var best = -1;
    var bestScore = -1;
    var at = index.text.indexOf(needle);

    for (var tries = 0; at !== -1 && tries < 50; tries++) {
        var score = 0;
        var i;

        for (
            i = 1;
            i <= prefix.length &&
            index.text[at - i] === prefix[prefix.length - i];
            i++
        ) {
            score++;
        }

        for (
            i = 0;
            i < suffix.length &&
            index.text[at + needle.length + i] === suffix[i];
            i++
        ) {
            score++;
        }

        if (score > bestScore) {
            best = at;
            bestScore = score;
        }

        at = index.text.indexOf(needle, at + 1);
    }

    if (best === -1) {
        return null;
    }

    var end = best + needle.length - 1;
    var range = document.createRange();
    range.setStart(index.nodes[best], index.offsets[best]);
    range.setEnd(index.nodes[end], index.offsets[end] + 1);

    return range;
}

// The Custom Highlight API marks text without changing the page's DOM.
function paint() {
    if (!window.CSS || !CSS.highlights || !window.Highlight || !document.body) {
        return;
    }

    CSS.highlights.delete(HIGHLIGHT);

    if (!wanted.length) {
        return;
    }

    var index = indexPage();
    var ranges = wanted
        .map(function (item) {
            return find(index, item);
        })
        .filter(Boolean);

    if (!ranges.length) {
        return;
    }

    var highlight = new Highlight();
    ranges.forEach(function (range) {
        highlight.add(range);
    });
    CSS.highlights.set(HIGHLIGHT, highlight);
}

function selection() {
    var selected = window.getSelection();

    if (!selected || selected.rangeCount === 0 || selected.isCollapsed) {
        return null;
    }

    var range = selected.getRangeAt(0);
    var text = selected.toString();

    // A text-transform changes what toString() returns; the page's own text wins.
    if (strip(range.toString()) !== strip(text)) {
        text = range.toString();
    }

    var quote = collapse(text);

    if (!quote || quote.length > MAX_QUOTE) {
        return null;
    }

    var before = document.createRange();
    before.setStart(document.body, 0);
    before.setEnd(range.startContainer, range.startOffset);
    var after = document.createRange();
    after.selectNodeContents(document.body);
    after.setStart(range.endContainer, range.endOffset);

    return {
        quote: quote,
        prefix: collapse(before.toString()).slice(-MAX_CONTEXT),
        suffix: collapse(after.toString()).slice(0, MAX_CONTEXT),
    };
}

function reportSelection() {
    var current = null;

    try {
        current = selection();
    } catch {
        current = null;
    }

    send({ type: 'artfct:review-selection', selection: current });
}

window.addEventListener('message', function (event) {
    if (event.origin !== APP_ORIGIN) {
        return;
    }

    if (event.source !== window.parent) {
        return;
    }

    var data = event.data;

    if (
        !data ||
        data.type !== 'artfct:review-quotes' ||
        !Array.isArray(data.quotes)
    ) {
        return;
    }

    wanted = data.quotes.slice(0, MAX_QUOTES).filter(function (item) {
        return item && typeof item.quote === 'string';
    });
    paint();
});

document.addEventListener('selectionchange', function () {
    window.clearTimeout(selectionTimer);
    selectionTimer = window.setTimeout(reportSelection, 150);
});

function start() {
    var style = document.createElement('style');
    style.textContent =
        '::highlight(' +
        HIGHLIGHT +
        '){background-color:rgba(112,26,36,.22);' +
        'text-decoration:underline 2px #701A24}';
    (document.head || document.documentElement).appendChild(style);
    // Pages that render their text with script get highlighted once it appears.
    new MutationObserver(function () {
        if (!wanted.length) {
            return;
        }

        window.clearTimeout(paintTimer);
        paintTimer = window.setTimeout(paint, 300);
    }).observe(document.body, {
        subtree: true,
        childList: true,
        characterData: true,
    });
    send({ type: 'artfct:review-ready' });
}

if (document.body) {
    start();
} else {
    document.addEventListener('DOMContentLoaded', start);
}
