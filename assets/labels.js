/**
 * TCC Label Printer — collects the ticked rows on the Products/Orders list and
 * POSTs them to admin-post.php (in a new tab) to render the print sheet.
 * POST is used (not a GET link) so large selections never hit URL-length limits.
 */
(function () {
    'use strict';

    function collectIds() {
        var ids = [];
        // WP posts list uses post[]; the HPOS orders list uses id[].
        var boxes = document.querySelectorAll('input[name="post[]"]:checked, input[name="id[]"]:checked');
        boxes.forEach(function (cb) {
            if (cb.value) {
                ids.push(cb.value);
            }
        });
        return ids;
    }

    function submitPrint(type, explicitId) {
        // Single-product editor supplies the product ID directly; list screens
        // collect the ticked rows.
        var ids = explicitId ? [explicitId] : collectIds();
        if (!ids.length) {
            window.alert(TCC_LP.noneMsg);
            return;
        }

        var form = document.createElement('form');
        form.method = 'POST';
        form.action = TCC_LP.url;
        form.target = '_blank';

        function add(name, value) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            form.appendChild(input);
        }

        add('action', TCC_LP.action);
        add('_wpnonce', TCC_LP.nonce);
        add('type', type);
        ids.forEach(function (id) {
            add('ids[]', id);
        });

        document.body.appendChild(form);
        form.submit();
        document.body.removeChild(form);
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-tcc-type]');
        if (!btn) {
            return;
        }
        e.preventDefault();
        submitPrint(btn.getAttribute('data-tcc-type'), btn.getAttribute('data-tcc-id'));
    });
})();
