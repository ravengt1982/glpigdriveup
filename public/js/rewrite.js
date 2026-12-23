(function () {
    'use strict';

    if (window.__gdrivestorageRewriteLoaded) {
        return;
    }
    window.__gdrivestorageRewriteLoaded = true;

    var cfg = window.CFG_GLPI || {};
    var rootDoc = String(cfg.root_doc || '').replace(/\/+$/, '');
    var targetPath = rootDoc + '/plugins/gdrivestorage/front/download.php';
    var ATTRS = ['href', 'src', 'data-src', 'poster', 'srcset'];

    function rewriteUrl(raw) {
        if (typeof raw !== 'string' || raw.indexOf('document.send.php') === -1) {
            return raw;
        }
        try {
            var isAbsolute = /^[a-z][a-z0-9+.-]*:\/\//i.test(raw);
            var parsed = new URL(raw, window.location.origin);
            if (parsed.origin !== window.location.origin) {
                return raw;
            }
            if (!/\/front\/document\.send\.php$/.test(parsed.pathname)) {
                return raw;
            }
            if (!parsed.searchParams.has('docid')) {
                return raw;
            }
            parsed.pathname = targetPath;
            if (isAbsolute) {
                return parsed.href;
            }
            return parsed.pathname + parsed.search + parsed.hash;
        } catch (e) {
            return raw;
        }
    }

    function rewriteAttr(el, attr) {
        if (!el || !el.getAttribute) {
            return;
        }
        var value = el.getAttribute(attr);
        if (!value) {
            return;
        }
        var out = value;
        if (attr === 'srcset') {
            out = value.split(',').map(function (part) {
                var bits = part.trim().split(/\s+/);
                if (bits.length > 0) {
                    bits[0] = rewriteUrl(bits[0]);
                }
                return bits.join(' ');
            }).join(', ');
        } else {
            out = rewriteUrl(value);
        }
        if (out && out !== value) {
            el.setAttribute(attr, out);
        }
    }

    function scanElement(el) {
        if (!el || el.nodeType !== 1) {
            return;
        }
        for (var i = 0; i < ATTRS.length; i++) {
            if (el.hasAttribute && el.hasAttribute(ATTRS[i])) {
                rewriteAttr(el, ATTRS[i]);
            }
        }
        if (el.querySelectorAll) {
            var nodes = el.querySelectorAll('[href],[src],[data-src],[poster],[srcset]');
            for (var j = 0; j < nodes.length; j++) {
                for (var k = 0; k < ATTRS.length; k++) {
                    if (nodes[j].hasAttribute(ATTRS[k])) {
                        rewriteAttr(nodes[j], ATTRS[k]);
                    }
                }
            }
        }
    }

    function scanNode(node) {
        if (!node) {
            return;
        }
        if (node.nodeType === 1) {
            scanElement(node);
        } else if (node.nodeType === 11 && node.querySelectorAll) {
            var nodes = node.querySelectorAll('[href],[src],[data-src],[poster],[srcset]');
            for (var i = 0; i < nodes.length; i++) {
                scanElement(nodes[i]);
            }
        }
    }

    function scanDocument() {
        scanElement(document.documentElement);
        var frames = document.querySelectorAll('iframe');
        for (var i = 0; i < frames.length; i++) {
            try {
                if (frames[i].contentDocument) {
                    scanElement(frames[i].contentDocument.documentElement);
                }
            } catch (e) {
                // iframe de otro origen: ignorar
            }
        }
    }

    if (window.MutationObserver) {
        var observer = new MutationObserver(function (mutations) {
            for (var i = 0; i < mutations.length; i++) {
                var mutation = mutations[i];
                if (mutation.type === 'attributes') {
                    rewriteAttr(mutation.target, mutation.attributeName);
                } else if (mutation.addedNodes) {
                    for (var j = 0; j < mutation.addedNodes.length; j++) {
                        scanNode(mutation.addedNodes[j]);
                    }
                }
            }
        });
        observer.observe(document.documentElement, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ATTRS
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', scanDocument);
    } else {
        scanDocument();
    }

    // Reescritura en el momento del clic para enlaces añadidos por scripts.
    document.addEventListener('click', function (event) {
        var target = event.target;
        var anchor = target && target.closest ? target.closest('a[href]') : null;
        if (anchor) {
            rewriteAttr(anchor, 'href');
        }
    }, true);

    // Ventanas emergentes que apuntan al endpoint nativo.
    var originalOpen = window.open;
    if (typeof originalOpen === 'function') {
        window.open = function (url) {
            var args = Array.prototype.slice.call(arguments);
            if (typeof args[0] === 'string') {
                args[0] = rewriteUrl(args[0]);
            }
            return originalOpen.apply(window, args);
        };
    }
})();
