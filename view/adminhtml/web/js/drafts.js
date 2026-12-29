define(['jquery', 'mage/translate', 'Magento_Ui/js/modal/confirm'], function ($, $t, confirm) {
    'use strict';

    return function (field, request, reset, update) {
        var active, board, enabled = field('draft-panel').length > 0;

        function reference(action, id, version) {
            return {
                id: id || 0,
                version: version || 0,
                title: field('draft-title').val().trim(),
                note: field('draft-note').val().trim(),
                action: action
            };
        }

        function changed() {
            return active && (active.proposal !== board.revision || active.title !== field('draft-title').val().trim() ||
                active.note !== field('draft-note').val().trim());
        }

        function stale() {
            return active && (active.baseline !== board.baseline || active.lost.length > 0);
        }

        function publication() {
            return active ? reference('publish', active.id, active.version) : null;
        }

        function ready() {
            if (!enabled || !board || field('draft-panel').prop('hidden')) {
                return true;
            }
            if (!active) {
                return !field('draft-title').val().trim() && !field('draft-note').val().trim();
            }
            return !stale() && !changed() && active.version === active.head;
        }

        function clear() {
            active = null;
            field('draft-title').add(field('draft-note')).val('');
        }

        function showSnapshot() {
            var list = field('snapshot').empty(), targets = new Map();

            board.products.forEach(function (item) {
                targets.set(item.id, item.to);
            });
            active.snapshot.forEach(function (item) {
                var next = targets.get(item.id);

                $('<div>').toggleClass('km-moved', item.to !== next).text(item.sku + ' · ' +
                    item.to + ' → ' + (next || $t('Removed'))).appendTo(list);
                targets.delete(item.id);
            });
            board.products.forEach(function (item) {
                if (targets.has(item.id)) {
                    $('<div class="km-moved">').text(item.sku + ' · ' + $t('Added') + ' → ' + item.to)
                        .appendTo(list);
                }
            });
        }

        function describe() {
            var warnings = [];

            field('versions').add(field('saved-order')).add(field('copy-draft')).prop('hidden', !active);
            field('save-draft').prop('hidden', !!active && active.version !== active.head)
                .text(stale() ? $t('Review and rebase') : $t('Save draft'));
            if (active) {
                field('draft-meta').text($t('Draft #%1 · Version %2 of %3 · Editor #%4 · %5 UTC')
                    .replace('%1', active.id).replace('%2', active.version).replace('%3', active.head)
                    .replace('%4', active.editor).replace('%5', active.savedAt));
                field('previous').prop('hidden', active.version <= 1);
                if (active.version !== active.head) {
                    warnings.push($t('Historical version. Open the latest version or save a copy.'));
                } else if (stale()) {
                    warnings.push($t('The catalog or listing changed. Compare both orders and rebase before publishing.'));
                } else if (changed()) {
                    warnings.push($t('Save your changes before publishing this draft.'));
                }
                if (active.lost.length) {
                    warnings.push($t('Pins that cannot be applied · %1').replace('%1', active.lost.join(', ')));
                }
            } else if (!ready()) {
                warnings.push($t('Save this draft or clear its name and note to publish directly.'));
            }
            field('draft-conflict').text(warnings.join(' '));
            update();
        }

        function render(result, restore) {
            var choices, oldChoice;

            if (!enabled) {
                return;
            }
            board = result;
            field('draft-panel').prop('hidden', restore);
            if (result.draft) {
                active = result.draft;
                field('draft-title').val(active.title);
                field('draft-note').val(active.note);
            }
            choices = field('choices');
            oldChoice = choices.val();
            choices.empty().append($('<option value="">').text($t('Choose a draft')));
            result.drafts.forEach(function (row) {
                $('<option>').val(row.draft_id).text('#' + row.draft_id + ' · ' + row.title + ' · v' + row.version)
                    .appendTo(choices);
            });
            choices.val(active ? active.id : oldChoice || '');
            if (active) {
                showSnapshot();
            }
            describe();
        }

        function open(id, version) {
            if (id) {
                request(reference('open', Number(id), version));
            } else {
                field('choices').trigger('focus');
            }
        }

        function save(copy) {
            var id = !copy && active ? active.id : 0, version = id ? active.version : 0;

            if (!field('draft-title').val().trim()) {
                field('draft-title').trigger('focus');
                field('draft-conflict').text($t('Enter a draft name.'));
                return;
            }
            if (id && stale()) {
                confirm({
                    title: $t('Rebase on the current catalog?'),
                    content: $t('Save the reviewed order as a new version. Earlier versions remain available.'),
                    actions: {confirm: function () {
                        request(reference('rebase', id, version));
                    }}
                });
            } else {
                request(reference('save', id, version));
            }
        }

        field('open-draft').on('click', function () {
            open(field('choices').val(), 0);
        });
        field('save-draft').on('click', function () {
            save(false);
        });
        field('copy-draft').on('click', function () {
            save(true);
        });
        field('previous').on('click', function () {
            open(active.id, active.version - 1);
        });
        field('latest-draft').on('click', function () {
            open(active.id, 0);
        });
        field('detach').on('click', reset);
        field('draft-title').add(field('draft-note')).on('input', describe);

        return {render: render, ready: ready, clear: clear, publication: publication};
    };
});
