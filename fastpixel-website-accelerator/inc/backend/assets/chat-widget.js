(function () {
    // Kagu chat widget.
    if (window.__kbChatbotLoaded || document.querySelector('script[data-fastpixel-chat-widget]')) {
        return;
    }
    var onLoad = function () {
        var script = document.createElement('script');
        script.src = 'https://chat.getkagu.com/widget.js?agent=ea37a4c495b5bcb8';
        script.async = true;
        script.setAttribute('data-fastpixel-chat-widget', '1');
        document.body.appendChild(script);
    };
    if (document.readyState === 'complete') {
        onLoad();
    } else {
        window.addEventListener('load', onLoad);
    }
})();
