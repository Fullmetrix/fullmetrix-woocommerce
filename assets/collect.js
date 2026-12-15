(function () {
    var config = window.fullmetrixCollect;
    if (!config || !window.fetch || !window.FormData) {
        return;
    }

    var delay = 20000;

    function pass() {
        var body = new FormData();
        body.append('action', config.action);
        body.append('nonce', config.nonce);
        window.fetch(config.url, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (response) {
                return response.ok ? response.json() : null;
            })
            .then(function (data) {
                if (data && data.more === true) {
                    window.setTimeout(pass, delay);
                }
            })
            .catch(function () {});
    }

    pass();
})();
