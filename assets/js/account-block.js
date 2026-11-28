/* Editor placeholder for the server-rendered "HULO business credit account" block. */
(function (blocks, element, i18n, blockEditor) {
    if (!blocks || !element) {
        return;
    }
    var el = element.createElement;
    var __ = i18n && i18n.__ ? i18n.__ : function (s) { return s; };
    var useBlockProps = blockEditor && blockEditor.useBlockProps ? blockEditor.useBlockProps : function (props) { return props; };
    blocks.registerBlockType('hulo/business-credit-account', {
        apiVersion: 3,
        title: __('HULO business credit account', 'hulo-business-credit'),
        icon: 'money-alt',
        category: 'widgets',
        supports: { align: ['wide', 'full'], html: false },
        edit: function () {
            return el('div', useBlockProps({ style: { padding: '16px', border: '1px dashed #999' } }), __('The signed-in customer’s credit account appears here.', 'hulo-business-credit'));
        },
        save: function () { return null; }
    });
})(window.wp && window.wp.blocks, window.wp && window.wp.element, window.wp && window.wp.i18n, window.wp && window.wp.blockEditor);
