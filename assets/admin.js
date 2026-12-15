jQuery(function ($) {
  const syncPreview = (preview) => {
    const items = preview.children('.avo-gallery-preview__item');
    items.find('.avo-gallery-preview__primary').remove();
    items.first().prepend($('<span />', {
      class: 'avo-gallery-preview__primary',
      text: window.avoAdmin?.primaryLabel || 'Primary',
    }));
    preview.closest('.avo-gallery-field').find('.avo-gallery-ids').val(
      items.map((_index, item) => $(item).data('attachment-id')).get().join(',')
    );
    const count = items.length;
    const template = count === 1
      ? (window.avoAdmin?.imageSelectedSingular || '%d image selected.')
      : (window.avoAdmin?.imageSelectedPlural || '%d images selected.');
    preview.closest('.avo-gallery-field').find('[data-avo-image-count]').text(template.replace('%d', count));
  };

  const previewItem = (attachment) => {
    const thumb = attachment.sizes && attachment.sizes.thumbnail ? attachment.sizes.thumbnail.url : attachment.url;
    const item = $('<span />', { class: 'avo-gallery-preview__item' }).attr('data-attachment-id', attachment.id);
    if (attachment.type === 'video') {
      $('<video />').attr({ src: attachment.url + '#t=0.1', preload: 'metadata', playsinline: '' }).prop('muted', true).appendTo(item);
      $('<span />', { class: 'avo-gallery-preview__video-badge', text: '\u25B6', 'aria-hidden': 'true' }).appendTo(item);
    } else {
      $('<img />').attr('src', thumb).attr('alt', '').appendTo(item);
    }
    $('<button />', {
      type: 'button',
      class: 'avo-gallery-preview__remove',
      'aria-label': window.avoAdmin?.removeImageLabel || 'Remove image',
      text: '×',
    }).appendTo(item);
    return item;
  };

  const enableSorting = (preview) => {
    if (typeof $.fn.sortable !== 'function' || preview.hasClass('ui-sortable')) {
      return;
    }

    preview.sortable({
      items: '.avo-gallery-preview__item',
      tolerance: 'pointer',
      update: function () { syncPreview($(this)); },
    });
  };

  $('.avo-gallery-preview').each(function () {
    enableSorting($(this));
  });

  $(document).on('click', '.avo-select-gallery', function (event) {
    event.preventDefault();
    const field = $(this).closest('.avo-gallery-field');
    const preview = field.find('.avo-gallery-preview');
    const frame = wp.media({
      title: window.avoAdmin?.frameTitle || 'Select attribute gallery images',
      button: { text: window.avoAdmin?.frameButton || 'Use selected images' },
      multiple: true,
      library: { type: ['image', 'video'] },
    });

    frame.on('select', function () {
      const attachments = frame.state().get('selection').toJSON();
      const existingIds = new Set(preview.children('.avo-gallery-preview__item').map((_index, item) => String($(item).data('attachment-id'))).get());
      attachments.forEach(function (attachment) {
        if (attachment.type === 'video' && !/^video\/(mp4|webm)$/.test(attachment.mime || '')) return;
        if (existingIds.has(String(attachment.id))) return;
        previewItem(attachment).appendTo(preview);
        existingIds.add(String(attachment.id));
      });
      syncPreview(preview);
      enableSorting(preview);
    });

    frame.open();
  });

  $(document).on('click', '.avo-clear-gallery', function (event) {
    event.preventDefault();
    const field = $(this).closest('.avo-gallery-field');
    field.find('.avo-gallery-ids').val('');
    field.find('.avo-gallery-preview').empty();
    syncPreview(field.find('.avo-gallery-preview'));
  });

  $(document).on('click', '.avo-gallery-preview__remove', function (event) {
    event.preventDefault();
    const preview = $(this).closest('.avo-gallery-preview');
    $(this).closest('.avo-gallery-preview__item').remove();
    syncPreview(preview);
  });
});

jQuery(function ($) {
  const panel = $('#avo_stock_control_panel');
  if (!panel.length) {
    return;
  }

  const settings = window.avoAdmin || {};
  const status = panel.find('.avo-stock-status');
  const rows = panel.find('.avo-stock-control__row');
  const applyButtons = panel.find('.avo-stock-apply');
  const toggleButton = panel.find('.avo-stock-toggle-all');
  const selectAll = panel.find('.avo-stock-select-all');

  const rowTokens = (row) => row.data('tokens') || [];
  const rowChecks = () => panel.find('.avo-stock-select');

  const syncState = () => {
    const checks = rowChecks();
    const checked = checks.filter(':checked');
    applyButtons.prop('disabled', !checked.length);
    selectAll.prop({
      checked: checks.length > 0 && checked.length === checks.length,
      indeterminate: checked.length > 0 && checked.length < checks.length,
    });

    panel.find('.avo-stock-select-option').each(function () {
      const token = $(this).attr('data-attribute') + '=' + $(this).attr('data-value');
      const matching = rows.filter((_i, row) => rowTokens($(row)).includes(token)).find('.avo-stock-select');
      const on = matching.filter(':checked').length;
      $(this).prop({
        checked: matching.length > 0 && on === matching.length,
        indeterminate: on > 0 && on < matching.length,
      });
    });
  };

  const syncToggle = () => {
    const allOut = rows.find('.avo-stock-control__badge').filter('[data-in-stock="1"]').length === 0;
    toggleButton.attr('data-all-out', allOut ? '1' : '0').text(allOut ? settings.allIn : settings.allOut);
  };

  const showStatus = (text) => status.text(text || '');

  panel.on('change', '.avo-stock-select-option', function () {
    const token = $(this).attr('data-attribute') + '=' + $(this).attr('data-value');
    const checked = $(this).prop('checked');
    rows.filter((_i, row) => rowTokens($(row)).includes(token)).find('.avo-stock-select').prop('checked', checked);
    syncState();
  });

  panel.on('change', '.avo-stock-select', syncState);

  selectAll.on('change', function () {
    rowChecks().prop('checked', $(this).prop('checked'));
    syncState();
  });

  const send = (ids, newStatus) => {
    const buttons = panel.find('button');
    buttons.prop('disabled', true);
    showStatus('');
    $.post(settings.ajaxUrl, {
      action: 'avo_set_variations_stock',
      nonce: settings.stockNonce,
      product_id: panel.attr('data-product-id'),
      status: newStatus,
      variation_ids: ids,
    })
      .done((response) => {
        if (!response?.success) {
          showStatus(response?.data?.message || settings.stockError);
          return;
        }
        const inStock = newStatus === 'instock';
        response.data.updated.forEach((id) => {
          const row = rowChecks().filter((_i, el) => String($(el).val()) === String(id)).closest('.avo-stock-control__row');
          row.find('.avo-stock-control__badge')
            .attr('data-in-stock', inStock ? '1' : '0')
            .toggleClass('is-in-stock', inStock)
            .toggleClass('is-out-of-stock', !inStock)
            .text(inStock ? settings.inStock : settings.outOfStock);
        });
        showStatus(response.data.message);
        syncToggle();
        // Loaded variation fields still hold the old stock and would overwrite it on the next product update.
        $('#variable_product_options').trigger('reload');
      })
      .fail((xhr) => showStatus(xhr.responseJSON?.data?.message || settings.stockError))
      .always(() => {
        buttons.prop('disabled', false);
        syncState();
      });
  };

  panel.on('click', '.avo-stock-apply', function () {
    const ids = rowChecks().filter(':checked').map((_i, el) => $(el).val()).get();
    if (ids.length) {
      send(ids, $(this).attr('data-status'));
    }
  });

  toggleButton.on('click', function () {
    const allOut = $(this).attr('data-all-out') === '1';
    if (!allOut && !window.confirm(settings.confirmAllOut)) {
      return;
    }
    send(rowChecks().map((_i, el) => $(el).val()).get(), allOut ? 'instock' : 'outofstock');
  });

  syncState();
});
