window.initWorkorderRoMatrix = function (content, appendTo = () => document.body) {
    const popovers = typeof window.tippy === 'function'
        ? Array.from(content.querySelectorAll('.main-ro-number')).map(button => window.tippy(button, {
            content: button.nextElementSibling.content.firstElementChild.cloneNode(true),
            trigger: 'click', interactive: true, placement: 'auto', appendTo,
            theme: 'avia-dark', maxWidth: 280, aria: {content: 'describedby', expanded: false},
            onShow(instance) {
                popovers.forEach(other => { if (other !== instance) other.hide(); });
                button.setAttribute('aria-expanded', 'true');
            },
            onHide() { button.setAttribute('aria-expanded', 'false'); },
        })) : [];

    return {
        hide: () => popovers.forEach(instance => instance.hide()),
        destroy: () => popovers.forEach(instance => instance.destroy()),
    };
};
