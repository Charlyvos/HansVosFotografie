/* Hans Vos Fotografie - beheer: volgorde aanpassen met pijlen en slepen. Zonder JavaScript slaan de pijlen direct op.
   Met JavaScript verplaatsen ze alleen op het scherm; Volgorde opslaan bewaart het resultaat. */
(function () {
    'use strict';

    var form = document.querySelector('form[data-sort-form]');
    var list = document.querySelector('[data-sort-list]');
    if (!form || !list) { return; }

    var input = form.querySelector('input[name="volgorde"]');
    var initial = input.value;
    var dragged = null;
    var saving = false;

    function items() { return Array.prototype.slice.call(list.querySelectorAll('[data-sort-item]')); }

    function update() {
        input.value = items().map(function (item) { return item.getAttribute('data-id'); }).join(',');
    }

    items().forEach(function (item) { item.setAttribute('draggable', 'true'); });

    list.addEventListener('click', function (event) {
        var button = event.target.closest('[data-move]');
        if (!button) { return; }
        event.preventDefault();
        var item = button.closest('[data-sort-item]');
        var all = items();
        var other = all[all.indexOf(item) + Number(button.getAttribute('data-move'))];
        if (!other) { return; }
        list.insertBefore(item, button.getAttribute('data-move') === '-1' ? other : other.nextSibling);
        update();
        button.focus();
    });

    list.addEventListener('dragstart', function (event) {
        dragged = event.target.closest('[data-sort-item]');
        if (dragged && event.dataTransfer) {
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', dragged.getAttribute('data-id'));
        }
    });
    list.addEventListener('dragover', function (event) {
        var target = event.target.closest('[data-sort-item]');
        if (!dragged || !target) { return; }
        event.preventDefault();
        if (target === dragged) { return; }
        var all = items();
        list.insertBefore(dragged, all.indexOf(dragged) < all.indexOf(target) ? target.nextSibling : target);
        update();
    });
    list.addEventListener('drop', function (event) { event.preventDefault(); });
    list.addEventListener('dragend', function () { dragged = null; });

    form.addEventListener('submit', function () { saving = true; });
    window.addEventListener('beforeunload', function (event) {
        if (!saving && input.value !== initial) { event.preventDefault(); event.returnValue = ''; }
    });
}());
