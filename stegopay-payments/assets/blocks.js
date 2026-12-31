/* Registers the payment method with WooCommerce's block checkout. Plain script: no build step. */
(function () {
  var wc = window.wc || {}, wp = window.wp || {};
  if (!wc.wcBlocksRegistry || !wc.wcSettings || !wp.element) return;
  var s = wc.wcSettings.getSetting('stegopay_data', {});
  var el = wp.element.createElement;
  var decode = (wp.htmlEntities && wp.htmlEntities.decodeEntities) || function (x) { return x; };
  var title = decode(s.title || 'Cryptocurrency');
  var Content = function () { return el('div', null, decode(s.description || '')); };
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
