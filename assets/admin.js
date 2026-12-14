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
  $(document).on('click', '.avo-set-out-of-stock', function () {
    const button = $(this);
    const settings = window.avoAdmin || {};
    if (!window.confirm((settings.stockConfirm || '%s').replace('%s', button.attr('data-label')))) {
      return;
    }
    const status = button.siblings('.avo-stock-status');
    const fail = (response) => status.text(response?.data?.message || settings.stockError);

    button.prop('disabled', true);
    status.text('');
    $.post(settings.ajaxUrl, {
      action: 'avo_set_option_out_of_stock',
      nonce: settings.stockNonce,
      product_id: button.attr('data-product-id'),
      attribute: button.attr('data-attribute'),
      value: button.attr('data-value'),
    })
      .done((response) => {
        if (!response?.success) {
          fail(response);
          return;
        }
        status.text(response.data.message);
        // Loaded variation fields still hold the old stock and would overwrite it on the next product update.
        $('#variable_product_options').trigger('reload');
      })
      .fail((xhr) => fail(xhr.responseJSON))
      .always(() => button.prop('disabled', false));
  });
});
