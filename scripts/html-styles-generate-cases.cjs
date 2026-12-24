#!/usr/bin/env node
/**
 * Dev-only: writes differential cases for the parts of the style resolver that read page-wide custom properties, exact compound
 * and descendant/child selectors, and media queries (see scripts/html-styles-differential.cjs).
 *
 *   node scripts/html-styles-generate-cases.cjs hand   <out.json>          hand-written cases (each with and without a doctype)
 *   node scripts/html-styles-generate-cases.cjs pairs  <out.json>          every outer/inner element pair under chain rules
 *   node scripts/html-styles-generate-cases.cjs random <out.json> <seed> <count>   seeded random sheets over random trees
 */
'use strict';
const fs = require('fs');

function rng(seed) { let a = seed >>> 0; return () => { a |= 0; a = (a + 0x6d2b79f5) | 0; let t = Math.imul(a ^ (a >>> 15), 1 | a); t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t; return ((t ^ (t >>> 14)) >>> 0) / 4294967296; }; }

const both = (out, name, body) => { out[`${name} std`] = '<!DOCTYPE html>' + body; out[`${name} quirks`] = body; };

function hand() {
  const o = {};
  const H = (name, css, body, extra = '') => both(o, name, `<html${extra}><head><style>${css}</style></head><body>${body}</body></html>`);
  const P = '<p role="k1">x</p><div class="a" role="k2"><p role="k3">y<span role="k4">s</span></p></div>';
  // ---- custom properties
  H('cv-basic', ':root{--c:#123456;--s:22px;--f:Georgia, serif;--w:700;--p:8px 16px;--r:6px;--m:640px} p{color:var(--c);font-size:var(--s);font-family:var(--f);font-weight:var(--w);padding:var(--p);border-radius:var(--r);max-width:var(--m)} .a{background:var(--c)}', P);
  H('cv-html-root-rank', 'html{--c:#111111} :root{--c:#222222} html{--c:#333333} p{color:var(--c)}', P);
  H('cv-important', ':root{--c:#111111 !important} :root{--c:#222222} p{color:var(--c)}', P);
  H('cv-important-html', 'html{--c:#111111 !important} :root{--c:#222222} p{color:var(--c)}', P);
  H('cv-list', ':root, html{--c:#454545} html, :root{--d:#565656} p{color:var(--c);background-color:var(--d)}', P);
  H('cv-nested-var', ':root{--base:#0a0b0c;--c:var(--base);--pad:4px;--p2:var(--pad) var(--pad)} p{color:var(--c);padding:var(--p2)}', P);
  H('cv-cycle', ':root{--a:var(--b);--b:var(--a)} p{color:#010101;color:var(--a)}', P);
  H('cv-self', ':root{--a:var(--a)} p{color:#010101;color:var(--a)}', P);
  H('cv-fallback-declared', ':root{--c:#787878} p{color:var(--c, #ff0000)}', P);
  H('cv-fallback-undeclared', 'p{color:var(--nope, #ff0000);font-size:var(--nope2, 30px)}', P);
  H('cv-undeclared', 'p{color:#010101;color:var(--nope)} div{background:var(--x)}', P);
  H('cv-glue', ':root{--n:5;--u:px;--h:#12} p{padding:var(--n)px;font-size:var(--n)var(--u);color:var(--h)3456} div{padding:var(--n)var(--u)}', P);
  H('cv-invalid-after', ':root{--bad:12px;--good:#232323} p{color:#ff0000;color:var(--bad)} .a{color:var(--good);font-size:var(--good)}', P);
  H('cv-case', ':root{--c:#101010;--C:#202020} p{color:var(--C)} .a{color:var(--c)}', P);
  H('cv-spaces', ':root{ --c :  #303030  ; --d:#404040;} p{color:var( --c );background-color:VAR(--d)}', P);
  H('cv-comments', ':root{--c:/*x*/#313131/*y*/;/* --c:#ff0000; */} p{color:var(/**/--c/**/)}', P);
  H('cv-initial', ':root{--c:initial;--d:inherit;--e:unset;--f:} p{color:var(--c);background-color:var(--d);font-size:var(--e);padding:var(--f)}', P);
  H('cv-redefined-class', ':root{--c:#111111} .a{--c:#222222} p{color:var(--c)}', P);
  H('cv-redefined-body', ':root{--c:#111111} body{--c:#222222} p{color:var(--c)}', P);
  H('cv-redefined-star', ':root{--c:#111111} *{--c:#222222} p{color:var(--c)}', P);
  H('cv-redefined-compound', ':root{--c:#111111} html.x{--c:#222222} :root.x{--d:#333333} p{color:var(--c);background-color:var(--d)}', P, ' class="x"');
  H('cv-redefined-inline', ':root{--c:#111111;--d:#222222} p{color:var(--c);background-color:var(--d)}', '<div style="--c:#999999"><p role="k1">x</p></div><p role="k2">y</p><p role="k3" style="color:var(--d)">z</p>');
  H('cv-inline-use', ':root{--c:#141414;--p:9px}', '<p role="k1" style="color:var(--c);padding:var(--p)">x</p><p role="k2" style="--c:#000001;color:var(--c)">y</p>');
  H('cv-media-false-def', ':root{--c:#111111} @media (max-width:600px){:root{--c:#222222}} p{color:var(--c)}', P);
  H('cv-media-true-def', ':root{--c:#111111} @media (min-width:600px){:root{--c:#222222}} p{color:var(--c)}', P);
  H('cv-media-true-first', '@media (min-width:600px){:root{--c:#222222}} :root{--c:#111111} p{color:var(--c)}', P);
  H('cv-media-unknown-def', ':root{--c:#111111} @media (orientation:landscape){:root{--c:#222222}} p{color:var(--c)}', P);
  H('cv-dark-def', ':root{--c:#111111;--bg:#fefefe} @media (prefers-color-scheme: dark){:root{--c:#eeeeee;--bg:#000000}} p{color:var(--c)} .a{background:var(--bg)}', P);
  H('cv-supports-def', ':root{--c:#111111} @supports (display:grid){:root{--c:#222222}} p{color:var(--c)}', P);
  H('cv-layer-def', '@layer base{:root{--c:#111111}} p{color:var(--c)}', P);
  H('cv-property', '@property --c{syntax:"<color>";inherits:false;initial-value:#ff0000} :root{--c:#111111} p{color:var(--c)}', P);
  H('cv-keyframes', ':root{--c:#111111} @keyframes k{from{--c:#ff0000}to{--c:#00ff00}} p{color:var(--c)} .a{animation:k 1s infinite}', P);
  H('cv-nested-rule-def', ':root{--c:#111111; .a{--c:#222222}} p{color:var(--c)}', P);
  H('cv-escape', ':root{--c:#111111} .a{-\\-c:#222222} p{color:var(--c)}', P);
  H('cv-escape-class', ':root{--c:#111111} .md\\:x{color:#ff0000} p{color:var(--c)}', P);
  H('cv-string-backslash', ':root{--c:#151515} p::before{content:"\\201C"} p{color:var(--c)}', P);
  H('cv-string-value', ':root{--f:"Open Sans", sans-serif;--q:"a;b"} p{font-family:var(--f)}', P);
  H('cv-url', ':root{--u:url(x.png);--c:#161616} p{background:var(--u);color:var(--c)} .a{background:url(var(--c))}', P);
  H('cv-in-function', ':root{--r:10;--g:20;--b:30;--col:10, 20, 30} p{color:rgb(var(--r), var(--g), var(--b))} .a{background-color:rgb(var(--col))}', P);
  H('cv-calc', ':root{--s:10px} p{font-size:calc(var(--s) * 2);padding:calc(var(--s))}', P);
  H('cv-em', ':root{--pad:2em;--fs:1.5em} p{font-size:20px;padding:var(--pad)} span{font-size:var(--fs)}', P);
  H('cv-rem', ':root{--pad:2rem;font-size:10px} p{padding:var(--pad);font-size:var(--pad)}', P);
  H('cv-shorthand-bg', ':root{--c:#171717;--g:linear-gradient(#000,#fff)} p{background:var(--c)} .a{background:var(--g)} span{background:var(--c) url(x.png)}', P);
  H('cv-weight-names', ':root{--w:bold;--n:normal;--x:bolder} p{font-weight:var(--w)} span{font-weight:var(--n)} .a{font-weight:var(--x)}', P);
  H('cv-align', ':root{--al:center;--st:start} p{text-align:var(--al)} .a{text-align:var(--st)}', P);
  H('cv-two-sheets', ':root{--c:#181818}</style><style>p{color:var(--c)} :root{--d:#191919}</style><style>.a{background:var(--d)}', P);
  H('cv-two-sheets-redef', ':root{--c:#181818} p{color:var(--c)}</style><style>.a{--c:#ff0000}', P);
  H('cv-open-sheet', ':root{--c:#181818} p{color:var(--c)} .a{color:#ff0000</style><style>:root{--c:#00ff00} span{color:var(--c)}', P);
  H('cv-open-root', 'p{color:var(--c)} :root{--c:#1a1a1a', P);
  H('cv-bang', ':root{--c:#1b1b1b !important;--d:#1c1c1c ! important;--e:a!b} p{color:var(--c);background-color:var(--d)} span{color:var(--e)}', P);
  H('cv-important-use', ':root{--c:#1d1d1d} p{color:var(--c) !important} #x{color:#ff0000}', '<p id="x" role="k1">x</p>');
  H('cv-var-name-forms', ':root{--a-b_c1:#1e1e1e;--é:#1f1f1f;--1:#212121;---:#232323} p{color:var(--a-b_c1);background-color:var(--é)} span{color:var(--1);background-color:var(---)}', P);
  H('cv-longhand-radius', ':root{--r:3px} p{border-top-left-radius:var(--r);border-radius:var(--r) 9px}', P);
  H('cv-marker', ':root{--o:1;--o2:.5;--t:none} p{opacity:var(--o);color:#242424} .a{opacity:var(--o2);color:#252525} span{transform:var(--t);font-size:20px}', P);
  H('cv-style-media-attr', ':root{--c:#262626} p{color:var(--c)}</style><style media="(max-width:600px)">:root{--c:#ff0000}', P);
  H('cv-body-style-block', 'p{color:var(--c)}', '<style>:root{--c:#272727}</style>' + P);
  H('cv-semicolonless', ':root{--c:#282828} p{color:var(--c)}', P);
  H('cv-dashdash-selector', ':root{--c:#292929} .btn--x:hover{color:#ff0000} .btn--x{color:var(--c)}', '<p class="btn--x" role="k1">x</p>');
  H('cv-font-shorthand', ':root{--f:italic 20px Georgia} p{font:var(--f)}', P);
  H('cv-all', ':root{--c:#2a2a2a} p{color:var(--c);all:unset} .a{all:initial;--c:#ff0000}', P);
  H('cv-number-zero', ':root{--z:0;--zp:0px} p{padding:var(--z);max-width:var(--zp)}', P);
  H('cv-var-in-var-fallback', ':root{--c:#2b2b2b} p{color:var(--c, var(--d))} .a{color:var(--d, var(--c))}', P);
  H('cv-minus-var', ':root{--n:5px} p{padding:-var(--n)} .a{padding:5px;padding:-var(--n)}', P);
  H('cv-important-inside', ':root{--c:#2c2c2c} p{color:var(--c)!important;color:#ff0000}', P);
  // ---- exact selectors
  const T = '<div class="a" id="i" role="k1"><div class="b" role="k2"><p class="c" role="k3">x<span class="d" role="k4">s</span></p></div><p class="c" role="k5">y</p></div><p class="c" role="k6">z</p><section class="b" role="k7"><div class="a" role="k8"><p class="c" role="k9">w</p></div></section>';
  H('ex-descendant', '.a p{color:#aa0000} .b .c{background-color:#00bb00} div span{font-size:21px} #i .d{font-weight:700}', T);
  H('ex-child', '.a > p{color:#aa0000} .b > .c{background-color:#00bb00} div > span{font-size:21px} body > .c{font-weight:700} html > .c{text-align:center}', T);
  H('ex-mixed', '.a .b > .c{color:#aa0000} .a > .b .d{background-color:#00bb00} section div p{font-size:23px} .b > .a > .c{padding:3px}', T);
  H('ex-backtrack', '.a > .b p{color:#aa0000} .b .a > p{background-color:#00bb00} div div > p{font-size:19px}', '<div class="a"><div class="x"><div class="a"><div class="b"><div class="y"><p role="k1">x</p></div></div></div></div></div><div class="b"><div class="a"><div class="a"><p role="k2">y</p></div></div></div>');
  H('ex-compound', 'p.c{color:#aa0000} .a.x{background-color:#00bb00} div#i.a{font-size:25px} .c.c{font-weight:700} p.c.zz{color:#ff0000}', T);
  H('ex-compound-chain', 'div.a p.c{color:#aa0000} div.a > div.b > p.c{background-color:#00bb00} section.b div.a{padding:5px}', T);
  H('ex-specificity', '.a .c{color:#111111} .c{color:#222222} p{color:#333333} .b .c{color:#444444} #i p{font-size:17px} .a .b .c{font-size:18px} p.c{font-weight:600} .a p{font-weight:500}', T);
  H('ex-order', '.a p{color:#111111} .b p{color:#222222} div p{font-size:17px} section p{font-size:18px}', T);
  H('ex-important', '.a p{color:#111111 !important} #i .c{color:#222222} .c{color:#333333 !important}', T);
  H('ex-inline-vs-chain', '.a p{color:#111111} .a .c{font-size:17px !important}', '<div class="a"><p class="c" style="color:#222222;font-size:30px" role="k1">x</p></div>');
  H('ex-root', ':root{color:#123123;font-size:20px} p{font-size:1rem} :root p{background-color:#fafafa} :root > body > .c{padding:2px} :root .a{max-width:500px}', T);
  H('ex-html-body', 'html body p{color:#aa0000} html > body > p{background-color:#00bb00} body p.c{font-size:22px} html.h body.bd .a{padding:4px} body.zz p{color:#ff0000}', T.replace('', ''), ' class="h"');
  H('ex-html-root-compound', 'html:root{color:#343434} :root.h{font-size:18px} html.h:root p{background-color:#fbfbfb} :root:root .c{padding:1px}', T, ' class="h"');
  H('ex-case', '.A p{color:#aa0000} .a P{background-color:#00bb00} #I .c{font-size:21px} DIV > p{font-weight:700} .a .C{padding:2px}', T);
  H('ex-hover-never', '.a:hover p{color:#ff0000} .a p:hover{color:#ff0000} .a:focus-within .c{background:#ff0000} p{color:#363636} .a:hover > .b .c{font-size:40px} .c{font-size:15px} a:hover span{color:#ff0000}', T);
  H('ex-not-exact', '.a p:first-child{color:#ff0000} .a + p{color:#00ff00} .a ~ section p{font-size:31px} .a [class]{background:#ff0000} .a *{padding:9px} * p{font-weight:700} .a :not(.zz){max-width:99px} p{color:#373737}', T);
  H('ex-universal', '*{padding:0;color:#383838} .a *{font-size:13px} * > p{font-weight:300}', T);
  H('ex-markers', '.a p{opacity:.5} .zz p{filter:blur(2px)} .b > .c{background-image:url(x.png)} p{color:#393939;background-color:#fcfcfc} .zz .c{transform:scale(2)} .c{font-size:15px}', T);
  H('ex-in-p-closed', '.o div{color:#aa0000} p > div{background-color:#00bb00} .o > span{font-size:21px} body > div{padding:6px}', '<p class="o">a<div role="k1">d<span role="k2">s</span></div><span role="k3">after</span></p><div class="o"><span role="k4">t</span></div>');
  H('ex-heading-in-heading', 'h1 h2{color:#aa0000} h1 > h2{background-color:#00bb00} body > h2{padding:6px}', '<h1 class="o">a<h2 role="k1">d</h2>b<span role="k2">s</span></h1>');
  H('ex-table', 'table tr{color:#aa0000} table > tr{background-color:#00bb00} tbody > tr > td{padding:6px} .t td{font-size:19px} table td span{font-weight:700} div table{max-width:300px} tr > .c{text-align:center} .w span{color:#0000aa}', '<div class="w"><table class="t" role="k1"><tr role="k2"><td class="c" role="k3">x<span role="k4">s</span></td></tr></table></div><table><tbody role="k5"><tr><th role="k6">h</th></tr></tbody></table>');
  H('ex-table-foster', '.t span{color:#aa0000} table > span{background-color:#00bb00} div > span{padding:6px} .w span{font-size:19px}', '<div class="w"><table class="t"><span role="k1">fostered</span><tr><td>x</td></tr></table></div>');
  H('ex-list', 'ul li{color:#aa0000} ul > li{background-color:#00bb00} li li{font-size:14px} ol > li > ul > li{font-weight:700} .l > li span{padding:2px}', '<ul class="l"><li role="k1">a<span role="k2">s</span><ol><li role="k3">b<ul><li role="k4">c</li></ul></li></ol></li></ul>');
  H('ex-formatting', 'b i{color:#aa0000} b > i{background-color:#00bb00} a span{font-size:14px} em strong em{font-weight:900} p b{padding:1px}', '<p><b role="k1">a<i role="k2">b</i></b><a href="#" role="k3">l<span role="k4">s</span></a><em><strong><em role="k5">e</em></strong></em></p>');
  H('ex-misnested', 'b p{color:#aa0000} p b{background-color:#00bb00} i b{font-size:14px} div > i{padding:1px}', '<div><b>a<p role="k1">p<i>i</b>j</i></p><b role="k2">x</b></div>');
  H('ex-details', 'details p{color:#aa0000} details > summary{background-color:#00bb00} summary span{font-size:14px} details > p{padding:1px}', '<details open><summary role="k1">s<span role="k2">t</span></summary><p role="k3">p</p></details>');
  H('ex-button', 'button span{color:#aa0000} .x > button{background-color:#00bb00} div button{font-size:14px;padding:3px}', '<div class="x"><button role="k1">b<span role="k2">s</span></button></div>');
  H('ex-ids-multi', '#i #j{color:#aa0000} #i > #j{background-color:#00bb00} #j#j{font-size:14px} div#i p#j{padding:1px} #i#zz p{color:#ff0000}', '<div id="i"><p id="j" role="k1">x</p></div>');
  H('ex-dup-id-space', '#a .c{color:#aa0000} .c{color:#3a3a3a}', '<div id="a b"><p class="c" role="k1">x</p></div><div id=" a"><p class="c" role="k2">y</p></div><div id="a"><p class="c" role="k3">z</p></div>');
  H('ex-class-ws', '.a .c{color:#aa0000} .a.b > .c{background-color:#00bb00}', '<div class="  a\tb\n"><p class="x  c" role="k1">x</p></div>');
  H('ex-head-body', 'head ~ body p{color:#ff0000} html > head + body .c{font-size:44px} p{color:#3b3b3b}', T);
  H('ex-two-sheets-merge', '.x</style><style>p{color:#3c3c3c}', '<div class="x"><p role="k1">in</p></div><p role="k2">out</p>');
  H('ex-two-sheets-comma', '.x,</style><style>p{color:#3d3d3d}', '<div class="x"><p role="k1">in</p></div><p role="k2">out</p>');
  H('ex-open-rule', '.x p{color:#aa0000;</style><style>p{background-color:#00bb00}', '<div class="x"><p role="k1">in</p></div><p role="k2">out</p>');
  H('ex-long-chain', 'html body div div div p{color:#aa0000} body > div > div > div > p{background-color:#00bb00} div div div div p{font-size:33px}', '<div><div><div><p role="k1">x</p></div></div></div><div><div><div><div><p role="k2">y</p></div></div></div></div>');
  H('ex-same-rule-merge', '.a p{color:#111111} .b p{color:#222222} .a p{font-size:17px} .a  >  p{font-weight:700} .a p{color:#333333}', T);
  H('ex-nav', 'nav a{color:#aa0000} nav ul li a{font-size:15px} .nav > ul > li{padding:4px} header nav{background-color:#101010} footer p{color:#3e3e3e}', '<header role="k1"><nav class="nav" role="k2"><ul><li role="k3"><a href="#" role="k4">l</a></li></ul></nav></header><footer><p role="k5">f</p></footer>');
  H('ex-section-heading', 'section h2{color:#aa0000;font-size:36px} .hero h1{font-size:56px;font-weight:700} .hero p{color:#e8dccf;max-width:640px} article > h3{font-weight:400}', '<section class="hero"><div><h1 role="k1">h</h1><p role="k2">p</p></div></section><section><h2 role="k3">h2</h2><article><h3 role="k4">h3</h3></article></section>');
  H('ex-svg-math', 'div span{color:#aa0000} math mi{color:#00aa00} div > math{font-size:20px} math > mi{background-color:#00bb00}', '<div><math role="k1"><mi role="k2">x</mi></math><span role="k3">s</span></div>');
  H('ex-ruby', 'ruby rt{color:#aa0000} ruby > rt{background-color:#00bb00} div ruby{font-size:20px}', '<div><ruby role="k1">a<rt role="k2">b</rt></ruby></div>');
  H('ex-fieldset', 'fieldset legend{color:#aa0000} fieldset > p{background-color:#00bb00} div fieldset{font-size:20px}', '<div><fieldset role="k1"><legend role="k2">l</legend><p role="k3">p</p></fieldset></div>');
  H('ex-template-noscript', 'div p{color:#aa0000} div > p{background-color:#00bb00} div > noscript p{font-size:44px}', '<div><template><p>t</p></template><noscript><p>n</p></noscript><p role="k1">p</p></div>');
  // ---- media
  const M = (name, q) => H('mq-' + name, `p{color:#111111;font-size:12px} @media ${q}{p{color:#222222;font-size:30px} .a{background-color:#00bb00}}`, P);
  ['(max-width:768px)', '(min-width:768px)', '(max-width: 1280px)', '(min-width: 1280px)', '(max-width: 1279px)', '(min-width: 1281px)', '(max-width:1279.99px)', '(min-width:1280.01px)',
    'screen', 'print', 'all', 'only screen', 'only print', 'not print', 'not screen', 'not all', 'screen and (min-width:600px)', 'only screen and (max-width:600px)', 'print and (min-width:600px)', 'screen and (min-width:600px) and (max-width:1400px)',
    'screen and (min-width:600px) and (max-width:1200px)', '(min-width:600px) and (max-width:1400px)', 'screen, print', 'print, screen', 'print, (max-width:600px)', '(max-width:600px), (min-width:1000px)', '(max-width:600px), (orientation:landscape)',
    '(min-width:48em)', '(max-width:48em)', '(min-width:80em)', '(max-width:80em)', '(min-width:80.01em)', '(min-width:48rem)', '(max-width:79.99rem)', '(width >= 768px)', '(width > 1280px)', '(width <= 1280px)', '(width < 1280px)', '(768px <= width)', '(1280px < width)', '(600px <= width <= 1400px)', '(width: 1280px)', '(width: 1281px)',
    '(prefers-color-scheme: dark)', '(prefers-color-scheme: light)', '(prefers-reduced-motion: reduce)', '(prefers-reduced-motion: no-preference)', '(orientation: landscape)', '(orientation: portrait)', '(min-height: 100px)', '(hover: hover)', '(min-resolution: 2dppx)', '(max-width:600px) and (orientation:landscape)', '(min-width:600px) and (orientation:landscape)',
    '(max-width:600px) or (min-width:1000px)', '(min-width:600px) or (max-width:100px)', 'not (max-width:600px)', '(not (max-width:600px))', '((min-width:600px) and (max-width:1400px))', '(max-width:600px) and ((min-width:0px) or (hover))', '(hover) or ((orientation:landscape) and (max-width: 600px) and (color))',
    'SCREEN AND (MIN-WIDTH:600PX)', '  screen   and   ( min-width : 600px )  ', 'screen and(min-width:600px)', 'screen and (min-width:600)', '(min-width:0)', '(max-width:0)', '(min-width:-1px)', '(min-width:600px', '(min-width:600px))', 'tv and (min-width:600px)', 'screen and', 'and (min-width:600px)', '(max-width:600px) and', 'unknown', '(unknown-feature)', '(max-width:600px) and (unknown-feature)', '(min-width:600px) and (unknown-feature)', 'screen and (max-width:600px), not all',
    '(min-width: calc(600px))', '(min-width:600px)/**/', '/**/(max-width:600px)', '(max-width:100vw)', '(min-width:1e3px)', '(min-width:+600px)', '(color)', 'screen and (color)', '(min-width:600px) and (min-width:700px) and (min-width:2000px)', '(aspect-ratio: 16/10)', '(max-width:600px), ', ', (max-width:600px)', '',
  ].forEach((q, i) => M(String(i).padStart(3, '0'), q));
  H('mq-nested-true-false', 'p{color:#111111} @media (min-width:600px){@media (max-width:700px){p{color:#222222}} p{font-size:21px}}', P);
  H('mq-nested-true-true', 'p{color:#111111} @media screen{@media (min-width:700px){p{color:#222222}}}', P);
  H('mq-nested-false-true', 'p{color:#111111} @media print{@media (min-width:700px){p{color:#222222}}}', P);
  H('mq-in-supports', 'p{color:#111111} @supports (display:grid){@media (min-width:700px){p{color:#222222}}}', P);
  H('mq-supports-in-media', 'p{color:#111111} @media (min-width:700px){@supports (display:grid){p{color:#222222}} .a{background-color:#00bb00}}', P);
  H('mq-layer-in-media', 'p{color:#111111} @media (min-width:700px){@layer x{p{color:#222222 !important}} p{font-size:19px}}', P);
  H('mq-order', '@media (min-width:600px){p{color:#111111}} p{color:#222222} @media (min-width:700px){p{font-size:20px}} p{font-size:10px} @media (min-width:800px){p{font-size:30px}}', P);
  H('mq-specificity', '@media (min-width:600px){p{color:#111111}} .a p{color:#222222} @media (min-width:700px){.zz p{color:#333333} div > p{font-size:20px}}', P);
  H('mq-important', '@media (min-width:600px){p{color:#111111 !important}} .a p{color:#222222}', P);
  H('mq-false-important', '@media (max-width:600px){p{color:#111111 !important} *{padding:0 !important}} .a p{color:#222222;padding:3px}', P);
  H('mq-chain', '@media (min-width:600px){.a p{color:#111111} .a > p span{background-color:#00bb00}} @media (max-width:600px){.a p{color:#ff0000} .a span{font-size:50px}}', P);
  H('mq-open', 'p{color:#111111} @media (min-width:600px){p{color:#222222} .a{background-color:#00bb00}', P);
  H('mq-open-false', 'p{color:#111111} @media (max-width:600px){p{color:#222222}', P);
  H('mq-stray', 'p{color:#111111} @media (min-width:600px){p{color:#222222} ) } div{background-color:#00bb00} span{color:#00aa00}', P);
  H('mq-trailing-prelude', 'p{color:#111111} @media (min-width:600px){p{font-size:20px} .a } span{color:#00aa00} div{background-color:#00bb00}', P);
  H('mq-trailing-prelude-false', 'p{color:#111111} @media (max-width:600px){p{font-size:20px} .a } span{color:#00aa00} div{background-color:#00bb00}', P);
  H('mq-import-inside', '@media (min-width:600px){@import url(x.css); p{color:#222222}} span{color:#00aa00}', P);
  H('mq-upper', '@MEDIA (min-width:600px){p{color:#222222}} @Media (max-width:600px){span{color:#ff0000}}', P);
  H('mq-escaped-name', '@me\\64ia (max-width:600px){p{color:#222222}} span{color:#00aa00}', P);
  H('mq-mobile-first', '.a{padding:8px} p{font-size:14px;color:#111111} @media (min-width:768px){.a{padding:24px} p{font-size:18px}} @media (min-width:1024px){.a{padding:48px} p{font-size:20px}} @media (min-width:1440px){.a{padding:96px} p{font-size:24px}}', P);
  H('mq-desktop-first', '.a{padding:96px} p{font-size:24px} @media (max-width:1440px){.a{padding:48px}} @media (max-width:1024px){.a{padding:24px} p{font-size:18px}} @media (max-width:768px){.a{padding:8px} p{font-size:14px}}', P);
  H('mq-keyframes-in-media', '@media (min-width:600px){@keyframes k{from{color:#ff0000}} p{color:#222222}}', P);
  H('mq-nested-in-rule', 'p{color:#111111; @media (min-width:600px){color:#222222}} .a{background-color:#00bb00; @media (max-width:600px){background-color:#ff0000}}', P);
  H('mq-deep', '@media screen{@media screen{@media screen{@media screen{@media screen{@media screen{@media screen{@media screen{@media screen{@media screen{p{color:#222222}}}}}}}}}}} span{color:#00aa00}', P);
  return o;
}

function pairs() {
  const o = {};
  const tags = ['div', 'p', 'span', 'a', 'b', 'i', 'em', 'strong', 'h1', 'h2', 'h3', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'table', 'tbody', 'tr', 'td', 'th', 'caption', 'section', 'article', 'header', 'footer',
    'nav', 'main', 'aside', 'figure', 'figcaption', 'blockquote', 'pre', 'button', 'label', 'small', 'center', 'font', 'details', 'summary', 'address', 'fieldset', 'legend', 'ruby', 'rt', 'nobr', 'code', 'mark', 'hgroup', 'menu', 'u', 's', 'big', 'tt', 'cite', 'q', 'sub', 'time', 'search', 'optgroup', 'option', 'thead', 'tfoot', 'colgroup', 'dir', 'listing', 'xmp', 'plaintext', 'marquee', 'meter', 'progress', 'output', 'kbd', 'abbr', 'bdo', 'data', 'dfn', 'ins', 'del', 'var', 'samp', 'wbr', 'hr', 'br', 'img'];
  const css = '.o .i{color:#aa0000} .o > .i{background-color:#00bb00} .w .o .i{font-weight:900} .w > .o > .i{font-size:27px} .o .i .t{text-align:right} .i > .t{color:#0000cc} body > .i{max-width:333px} .w > .i{border-radius:7px} .o > .t{background-color:#cc00cc} .w .t{font-family:Verdana}';
  for (const outer of tags) for (const inner of tags) {
    const body = `<div class="w"><${outer} class="o" role="k1">a<${inner} class="i" role="k2">b<span class="t" role="k3">c</span></${inner}>d<span class="t" role="k4">e</span></${outer}></div><p class="i" role="k5">after</p>`;
    both(o, `pr-${outer}-${inner}`, `<html><head><style>${css}</style></head><body>${body}</body></html>`);
  }
  return o;
}

function random(seed, count) {
  const R = rng(seed);
  const pick = (a) => a[Math.floor(R() * a.length)];
  const chance = (p) => R() < p;
  const tags = ['div', 'div', 'div', 'p', 'span', 'section', 'h2', 'a', 'article', 'b'];
  const classes = ['a', 'b', 'c', 'A'];
  const ids = ['i', 'j', 'I'];
  const colours = ['#101010', '#202020', '#303030', '#404040', '#505050', '#aa0000', '#00aa00', '#0000aa'];
  const o = {};
  const compound = () => {
    let s = chance(0.35) ? pick([...tags, 'html', 'body', 'DIV']) : '';
    if (chance(0.6) || s === '') s += '.' + pick(classes);
    if (chance(0.12)) s += '.' + pick(classes);
    if (chance(0.1)) s += '#' + pick(ids);
    if (chance(0.05)) s = ':root' + (chance(0.3) ? '.' + pick(classes) : '');
    if (chance(0.05)) s += pick([':hover', ':first-child', ':not(.a)', '::before', ':focus', '[class]', ':last-child', ':is(.a, .b)', ':where(.c)', ':link']);
    if (chance(0.04)) s = '*';
    return s;
  };
  const selector = () => {
    let s = compound();
    const n = chance(0.55) ? 1 + Math.floor(R() * 3) : 0;
    for (let k = 0; k < n; k++) s += pick([' ', ' ', ' ', ' > ', ' > ', '>', ' + ', ' ~ ']) + compound();
    return s;
  };
  const value = (prop, vars) => {
    if (chance(0.25) && vars.length) { const v = pick(vars); return chance(0.15) ? `var(${v}, ${pick(colours)})` : `var(${v})`; }
    switch (prop) {
      case 'color': case 'background-color': case 'background': return pick([...colours, 'red', 'rgb(1, 2, 3)', 'transparent', 'inherit', 'rgba(0,0,0,.5)', 'currentColor']);
      case 'font-size': return pick(['12px', '18px', '1.5em', '2rem', '120%', '30px', 'inherit', 'larger']);
      case 'font-weight': return pick(['400', '700', 'bold', 'normal', '300', 'bolder']);
      case 'text-align': return pick(['left', 'center', 'right', 'justify', 'start']);
      case 'padding': return pick(['4px', '4px 8px', '1em', '0', '2px 4px 6px 8px', '5%']);
      case 'padding-left': return pick(['3px', '1rem', '0']);
      case 'max-width': return pick(['600px', '40em', 'none', '80%']);
      case 'border-radius': return pick(['4px', '50%', '2px 4px', '999px']);
      case 'font-family': return pick(['Georgia', 'Verdana, sans-serif', '"Open Sans", Arial', 'monospace']);
      default: return pick(['.5', 'none', '1']);
    }
  };
  const props = ['color', 'color', 'background-color', 'background', 'font-size', 'font-weight', 'text-align', 'padding', 'padding-left', 'max-width', 'border-radius', 'font-family', 'opacity'];
  for (let c = 0; c < count; c++) {
    const names = ['--a', '--b', '--c', '--A', '--p'];
    const varValue = () => pick([...colours, '18px', '4px 8px', '700', 'center', 'Georgia', 'var(--a)', 'var(--b)', '600px', '.5']);
    const rule = () => {
      const sel = chance(0.2) ? selector() + ', ' + selector() : selector();
      const decls = [];
      const n = 1 + Math.floor(R() * 3);
      for (let k = 0; k < n; k++) { const p = pick(props); decls.push(`${p}:${value(p, names)}${chance(0.08) ? ' !important' : ''}`); }
      if (chance(0.06)) decls.push(`${pick(names)}:${varValue()}`);
      return `${sel}{${decls.join(';')}}`;
    };
    const rootRule = () => `${pick([':root', 'html', ':root, html', ':ROOT'])}{${names.filter(() => chance(0.7)).map((n) => `${n}:${varValue()}${chance(0.05) ? ' !important' : ''}`).join(';')}}`;
    const block = (depth) => {
      const parts = [];
      const n = 2 + Math.floor(R() * 6);
      for (let k = 0; k < n; k++) {
        const r = R();
        if (r < 0.12) parts.push(rootRule());
        else if (r < 0.3 && depth < 2) parts.push(`@media ${pick(['(max-width:768px)', '(min-width:768px)', 'screen and (min-width:1000px)', 'print', '(prefers-color-scheme:dark)', '(orientation:landscape)', '(min-width:1300px)', 'screen', '(max-width:1280px)', 'not print', '(min-width:600px) and (max-width:900px)'])}{${block(depth + 1)}}`);
        else if (r < 0.33 && depth < 2) parts.push(`@supports (display:grid){${block(depth + 1)}}`);
        else parts.push(rule());
      }
      return parts.join(' ');
    };
    let role = 0;
    const tree = (depth) => {
      const n = depth === 0 ? 2 + Math.floor(R() * 2) : Math.floor(R() * 3);
      let s = '';
      for (let k = 0; k < n; k++) {
        const t = pick(tags);
        const cls = chance(0.7) ? ` class="${[pick(classes), ...(chance(0.3) ? [pick(classes)] : [])].join(' ')}"` : '';
        const id = chance(0.15) ? ` id="${pick(ids)}"` : '';
        const st = chance(0.07) ? ` style="${pick(['color:var(--a)', '--a:#999999', 'padding:var(--p)', 'color:#abcdef', 'font-size:var(--b)'])}"` : '';
        s += `<${t}${cls}${id}${st} role="k${++role}">t${depth < 4 ? tree(depth + 1) : ''}</${t}>`;
      }
      return s;
    };
    const htmlAttr = chance(0.3) ? ` class="${pick(classes)}"` : '';
    const bodyAttr = chance(0.3) ? ` class="${pick(classes)}"` : '';
    const sheets = chance(0.15) ? `<style>${block(0)}</style><style>${block(0)}</style>` : `<style>${block(0)}</style>`;
    const page = `<html${htmlAttr}><head>${sheets}</head><body${bodyAttr}>${tree(0)}</body></html>`;
    o[`rnd-${seed}-${c}`] = (chance(0.75) ? '<!DOCTYPE html>' : '') + page;
  }
  return o;
}

const [mode, out, a, b] = process.argv.slice(2);
const cases = mode === 'hand' ? hand() : mode === 'pairs' ? pairs() : mode === 'random' ? random(parseInt(a, 10), parseInt(b, 10)) : null;
if (!cases || !out) { console.error('usage: html-styles-generate-cases.cjs hand|pairs|random <out.json> [seed count]'); process.exit(2); }
fs.writeFileSync(out, JSON.stringify(cases));
console.log(`${Object.keys(cases).length} cases -> ${out}`);
