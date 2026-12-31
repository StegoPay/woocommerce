/* Registers the payment method with WooCommerce's block checkout. Plain script: no build step. */
(function () {
  var wc = window.wc || {}, wp = window.wp || {};
  if (!wc.wcBlocksRegistry || !wc.wcSettings || !wp.element) return;
  var s = wc.wcSettings.getSetting('stegopay_data', {});
  var el = wp.element.createElement;
  var decode = (wp.htmlEntities && wp.htmlEntities.decodeEntities) || function (x) { return x; };
  var title = decode(s.title || 'Cryptocurrency');
  // The small "Powered by StegoPay" line under the option (the merchant can switch it off in the settings).
  var powered = s.poweredBy ? el('p', { className: 'crypto-powered-by', style: { margin: '4px 0 0', fontSize: '12px', lineHeight: 1.4, opacity: 0.7 } },
    'Powered by ', el('a', { href: 'https://stegopay.com', target: '_blank', rel: 'noopener', style: { color: 'inherit', textDecoration: 'underline' } }, 'StegoPay')) : null;
  var Content = function () { return el('div', null, s.description ? el('div', null, decode(s.description)) : null, powered); };
  wc.wcBlocksRegistry.registerPaymentMethod({
    name: 'stegopay',
    label: el('span', null, title),
    content: el(Content, null),
    edit: el(Content, null),
    canMakePayment: function () { return true; },
    ariaLabel: title,
    supports: { features: s.supports || ['products'] }
  });
})();
