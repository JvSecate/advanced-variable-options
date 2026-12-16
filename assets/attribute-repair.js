jQuery(function ($) {
  const settings = window.avoRepair || {};

  const list = (box, title, items) => {
    if (!items.length) {
      return;
    }
    $('<p />').append($('<strong />').text(title)).appendTo(box);
    const ul = $('<ul />').appendTo(box);
    items.forEach((item) => {
      $('<li />').append($('<a />', { href: item.url, text: item.name }), document.createTextNode(': ' + item.text)).appendTo(ul);
    });
  };

  $(document).on('click', '.avo-repair__run', function () {
    if (!window.confirm(settings.confirm)) {
      return;
    }
    const button = $(this);
    const progress = button.siblings('.avo-repair__progress');
    const box = $('.avo-repair__results').prop('hidden', true).empty();
    const found = [];
    let checked = 0;
    button.prop('disabled', true);

    const finish = () => {
      const pick = (key, text) => found.filter((item) => item[key].length).map((item) => ({ name: item.name, url: item.url, text: text(item[key]) }));
      const added = pick('added', (values) => values.join('; '));
      list(box, settings.repaired, added);
      list(box, settings.empty, pick('empty', (ids) => ids.map((id) => '#' + id).join(', ')));
      list(box, settings.failed, pick('failed', (values) => values.join(', ')));
      box.prop('hidden', box.is(':empty'));
      progress.text(settings.done.replace('%1$d', checked).replace('%2$d', added.length));
      button.prop('disabled', false);
    };

    const next = (after) => {
      $.post(settings.ajaxUrl, { action: 'avo_repair_attributes', nonce: settings.nonce, after })
        .done((response) => {
          if (!response?.success) {
            progress.text(response?.data?.message || settings.error);
            button.prop('disabled', false);
            return;
          }
          checked += response.data.checked;
          found.push(...response.data.results);
          progress.text(settings.progress.replace('%d', checked));
          if (response.data.done) {
            finish();
          } else {
            next(response.data.last);
          }
        })
        .fail(() => {
          progress.text(settings.error);
          button.prop('disabled', false);
        });
    };

    next(0);
  });
});
