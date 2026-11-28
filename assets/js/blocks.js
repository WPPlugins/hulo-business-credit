/* Pay on account in the Checkout block (no build step: wc.* and wp.* globals). */
(function () {
    var registry = window.wc && window.wc.wcBlocksRegistry;
    var settings = window.wc && window.wc.wcSettings;
    if (!registry || !settings) {
        return;
    }
    var el = window.wp.element.createElement;
    var useState = window.wp.element.useState;
    var useEffect = window.wp.element.useEffect;
    var decode = window.wp.htmlEntities.decodeEntities;
    var data = settings.getSetting('hulo_business_credit_data', {});
    var title = decode(data.title || 'Pay on account');

    function Content(props) {
        var po = useState('');
        var value = po[0];
        var setValue = po[1];
        var onPaymentSetup = props.eventRegistration.onPaymentSetup;
        var responseTypes = props.emitResponse.responseTypes;
        useEffect(function () {
            return onPaymentSetup(function () {
                if (data.requirePo && !value.trim()) {
                    return { type: responseTypes.ERROR, message: data.poMissing };
                }
                return { type: responseTypes.SUCCESS, meta: { paymentMethodData: { hulo_bc_po: value.trim() } } };
            });
        }, [onPaymentSetup, value]);
        return el('div', { className: 'hulo-bc-block' },
            data.description ? el('p', null, decode(data.description)) : null,
            data.available ? el('p', { className: 'hulo-bc-available' }, decode(data.available)) : null,
            data.notice ? el('p', { className: 'hulo-bc-ineligible' }, decode(data.notice)) : null,
            el('label', { htmlFor: 'hulo-bc-po', style: { display: 'block', marginTop: '8px' } }, decode(data.poLabel || '')),
            el('input', {
                id: 'hulo-bc-po', type: 'text', maxLength: 128, value: value, autoComplete: 'off',
                className: 'wc-block-components-text-input', style: { width: '100%' },
                onChange: function (e) { setValue(e.target.value); }
            })
        );
    }

    registry.registerPaymentMethod({
        name: 'hulo_business_credit',
        label: el('span', null, title),
        ariaLabel: title,
        content: el(Content, null),
        edit: el('div', null, decode(data.description || '')),
        canMakePayment: function () { return !!data.hasAccount; },
        supports: { features: data.supports || ['products'] }
    });
})();
