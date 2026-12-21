(function () {
  'use strict';
  const normalize = value => String(value).normalize('NFKD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase().trim().replace(/\s+/g, ' ');
  const aliases = {bg:['bulgarsk','Bulgarian','български'],ur:['urdu','اردو'],ta:['tamil','தமிழ்']};
  const name = (locale, code) => {try {return new Intl.DisplayNames([locale], {type:'language'}).of(code) || code;} catch (_) {return code;}};
  function describe(code, original, locale) {
    const english = name('en', code), rawLocal = name(locale, code), rawNative = name(code, code);
    const local = normalize(rawLocal) === normalize(code) ? original : rawLocal;
    const native = normalize(rawNative) === normalize(code) ? original : rawNative;
    return {label:[...new Set([local,native])].join(' · ')+' ('+code+')', search:normalize([code,original,local,native,english,name('nb',code),...(aliases[code]||[])].join(' '))};
  }
  if(typeof module !== 'undefined' && module.exports) module.exports = {normalize,describe};
  if(typeof document === 'undefined') return;
  document.querySelectorAll('[data-nnl-open]').forEach(link => link.addEventListener('click', function () {
    const target=document.getElementById(this.dataset.nnlOpen);
    if(target){target.open=true;const summary=target.querySelector('summary');if(summary){summary.tabIndex=-1;summary.focus({preventScroll:true});}}
  }));
  const search=document.getElementById('nnl-language-search'), choices=document.getElementById('nnl-language-choices');
  if(!search || !choices) return;
  const nb=/^(nb|nn|no)(-|_|$)/i.test(document.documentElement.lang), locale=nb?'nb':'en';
  const selected=document.getElementById('nnl-selected-only'), counter=document.getElementById('nnl-language-count'), empty=document.getElementById('nnl-language-empty');
  const rows=Array.from(choices.querySelectorAll('[data-nnl-code]')).map(el=>{
    const input=el.querySelector('input[type=checkbox]'), original=el.querySelector('input[type=hidden]').value;
    const description=describe(el.dataset.nnlCode,original,locale);
    el.querySelector('span').textContent=description.label;
    // Display names and filters never change saved customer labels or checkbox values.
    return {el,input,...description};
  });
  rows.sort((a,b)=>Number(b.input.checked)-Number(a.input.checked)||a.label.localeCompare(b.label,locale)).forEach(row=>choices.appendChild(row.el));
  const refresh=()=>{
    const query=normalize(search.value);let visible=0;
    rows.forEach(row=>{row.el.hidden=!(row.search.includes(query)&&(!selected.checked||row.input.checked));if(!row.el.hidden)visible++;});
    const checked=rows.filter(row=>row.input.checked).length;
    counter.textContent=nb?visible+' språk vist · '+checked+' valgt':visible+' languages shown · '+checked+' selected';
    empty.hidden=visible!==0;
  };
  search.addEventListener('input',refresh);selected.addEventListener('change',refresh);choices.addEventListener('change',refresh);refresh();
})();
