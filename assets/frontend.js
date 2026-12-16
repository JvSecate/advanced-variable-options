(() => {
  const selectors = Object.assign({
    card: '.product-card, li.product',
    cardImage: '.product-media img, img.attachment-woocommerce_thumbnail, img.wp-post-image',
    detail: '.product-detail-wrap, div.product',
    gallery: '.product-gallery, .woocommerce-product-gallery',
    mainImage: '.woocommerce-product-gallery__image img, .wp-post-image, .product-media img',
  }, window.avoFrontend?.selectors || {});

  const slugify = (value) => String(value || '')
    .trim()
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '');

  const escapeName = (value) => {
    if (window.CSS && typeof window.CSS.escape === 'function') {
      return window.CSS.escape(value);
    }
    return String(value || '').replace(/"/g, '\\"');
  };

  const normalizeAttributeKey = (key) => (
    key && key.startsWith('attribute_') ? key : `attribute_${String(key || '').replace(/^attribute_/, '')}`
  );

  // Videos from an attribute gallery play in place of the main image.
  const clearMainVideo = (scope) => {
    scope?.querySelectorAll('.avo-main-video').forEach((video) => {
      video.pause();
      video.remove();
    });
    scope?.querySelectorAll('.avo-main-media-hidden').forEach((el) => el.classList.remove('avo-main-media-hidden'));
  };

  const setMainVideo = (scope, videoUrl) => {
    if (!videoUrl || !scope) return;
    const img = scope.querySelector(selectors.mainImage);
    const holder = img?.closest('.woocommerce-product-gallery__image') || img?.parentElement;
    if (!holder) return;
    let video = holder.querySelector('.avo-main-video');
    if (!video) {
      Array.from(holder.children).forEach((child) => child.classList.add('avo-main-media-hidden'));
      video = document.createElement('video');
      video.className = 'avo-main-video';
      video.muted = true;
      video.loop = true;
      video.playsInline = true;
      video.controls = true;
      holder.appendChild(video);
    }
    if (video.getAttribute('src') !== videoUrl) {
      video.src = videoUrl;
    }
    const played = video.play();
    if (played && typeof played.catch === 'function') played.catch(() => {});
  };

  const setMainMedia = (scope, url, fullUrl, type) => {
    if (type === 'video') {
      setMainVideo(scope, url);
    } else {
      setMainImage(scope, url, fullUrl);
    }
  };

  // Swaps a card image with a fade. The Web Animations API ignores the CSS rules
  // themes use to switch animations off, so the fade always runs.
  const fadeImage = (img, url) => {
    img.dataset.avoPendingSrc = url;
    const changed = (img.currentSrc || img.src) !== url;
    const apply = () => {
      if (img.dataset.avoPendingSrc !== url) return; // A newer swap won.
      img.srcset = '';
      img.sizes = '';
      img.src = url;
      if (changed) img.animate?.([{ opacity: 0 }, { opacity: 1 }], { duration: 300, easing: 'ease' });
    };
    if (!changed) {
      apply();
      return;
    }
    // Load first, so the fade shows the new image and not the old one.
    const loader = new Image();
    loader.onload = apply;
    loader.onerror = apply;
    loader.src = url;
  };

  const setMainImage = (scope, imageUrl, fullUrl = '', imageSelector = selectors.mainImage) => {
    if (!imageUrl || !scope) return;
    if (imageSelector === selectors.mainImage) clearMainVideo(scope);
    const img = scope.querySelector(imageSelector);
    if (!img) return;
    if (!img.dataset.avoOriginalSrc) img.dataset.avoOriginalSrc = img.currentSrc || img.src;
    if (imageSelector === selectors.cardImage) {
      fadeImage(img, imageUrl);
      return;
    }
    img.src = imageUrl;
    img.srcset = '';
    img.sizes = '';
    const link = img.closest('a');
    if (link && link.closest('.woocommerce-product-gallery')) link.href = fullUrl || imageUrl;
  };

  const setCardDefaultImage = (card, swatch) => {
    const imageUrl = swatch?.getAttribute('data-avo-swatch-image') || '';
    const img = card?.querySelector(selectors.cardImage);
    if (!imageUrl || !img) return;
    img.src = imageUrl;
    img.srcset = '';
    img.sizes = '';
    img.dataset.avoOriginalSrc = imageUrl;
  };

  const setSelectValue = (form, rawName, value, dispatchChange = true) => {
    const name = normalizeAttributeKey(rawName);
    const select = form?.querySelector(`select[name="${escapeName(name)}"]`);
    if (!select) return false;
    const target = slugify(value);
    let matched = false;
    Array.from(select.options).forEach((option) => {
      if (option.value === value || slugify(option.value) === target) {
        select.value = option.value;
        matched = true;
      }
    });
    if (dispatchChange) {
      select.dispatchEvent(new Event('change', { bubbles: true }));
    }
    return matched;
  };

  const getVariations = (form) => {
    if (!form) return [];

    const raw = form.getAttribute('data-product_variations') || form.dataset.product_variations || '';
    if (raw && raw !== 'false') {
      try {
        const parsed = JSON.parse(raw);
        if (Array.isArray(parsed)) return parsed;
      } catch (e) {
        return [];
      }
    }

    if (window.jQuery) {
      const variations = window.jQuery(form).data('product_variations');
      if (Array.isArray(variations)) {
        return variations;
      }
    }

    return [];
  };

  const getVariationById = (form, variationId) => {
    const target = Number(variationId || 0);
    if (!target) return null;

    return getVariations(form).find((variation) => Number(variation?.variation_id || 0) === target) || null;
  };

  const applyVariationToForm = (form, variation, fallbackAttributes = {}) => {
    if (!form) return;

    const attributes = (variation && variation.attributes) || fallbackAttributes || {};
    Object.entries(attributes).forEach(([key, value]) => setSelectValue(form, key, value, false));

    const variationInput = form.querySelector('input[name="variation_id"]');
    if (variationInput) {
      variationInput.value = variation?.variation_id ? String(variation.variation_id) : '';
    }

    triggerWoo(form);
  };

  const triggerWoo = (form) => {
    if (!form || !window.jQuery) return;
    const $form = window.jQuery(form);
    $form
      .trigger('woocommerce_variation_select_change')
      .trigger('check_variations')
      .trigger('woocommerce_update_variation_values');
  };

  const attrsFrom = (swatch) => {
    try {
      return JSON.parse(swatch.getAttribute('data-avo-variation-attributes') || '{}') || {};
    } catch (e) {
      return {};
    }
  };

  const visualOnlyAttrs = (swatch) => {
    const key = swatch.getAttribute('data-avo-visual-attribute') || '';
    const value = swatch.getAttribute('data-avo-visual-value') || '';
    return key && value ? { [key]: value } : attrsFrom(swatch);
  };

  const updateUrl = (detailWrap) => {
    const form = detailWrap?.querySelector('form.variations_form');
    if (!form) return;
    const url = new URL(window.location.href);

    Array.from(url.searchParams.keys()).forEach((key) => {
      if (key.startsWith('attribute_') || key === 'variation_id') {
        url.searchParams.delete(key);
      }
    });

    const selectedVisual = detailWrap.querySelector('.avo-product-swatches--detail .avo-product-swatch.is-selected');
    const visualAttribute = normalizeAttributeKey(selectedVisual?.getAttribute('data-avo-visual-attribute') || '');
    const visualValue = selectedVisual?.getAttribute('data-avo-visual-value') || '';
    if (visualAttribute !== 'attribute_') {
      if (visualValue) {
        url.searchParams.set(visualAttribute, visualValue);
      } else {
        url.searchParams.delete(visualAttribute);
      }
    }

    window.history.replaceState({}, '', url.toString());
  };

  const updateGalleryThumbs = (detailWrap, visualValue = '') => {
    const gallery = detailWrap?.querySelector(selectors.gallery) || detailWrap;
    if (!gallery) return;
    const target = slugify(visualValue);
    const thumbs = Array.from(gallery.querySelectorAll('[data-avo-gallery-image]'));
    if (!thumbs.length) return;
    const hasOptionSpecificImages = thumbs.some((thumb) => Boolean(thumb.getAttribute('data-avo-gallery-visual-value')));

    thumbs.forEach((thumb) => {
      const value = thumb.getAttribute('data-avo-gallery-visual-value') || '';
      const matches = hasOptionSpecificImages ? Boolean(target && slugify(value) === target) : true;
      thumb.hidden = !matches;
      thumb.classList.toggle('is-avo-hidden', !matches);
      if (!matches) thumb.classList.remove('is-selected');
    });

    const visible = thumbs.filter((thumb) => !thumb.hidden);
    if (visible.length && !visible.some((thumb) => thumb.classList.contains('is-selected'))) {
      visible[0].classList.add('is-selected');
    }
  };

  const updateSizes = (detailWrap, visualValue) => {
    const block = detailWrap?.querySelector('[data-avo-size-options]');
    if (!block) return;
    let map = {};
    try {
      map = JSON.parse(block.getAttribute('data-avo-size-map') || '{}');
    } catch (e) {
      map = {};
    }
    const visualMap = map[slugify(visualValue)] || map[visualValue] || map.all || {};
    const form = detailWrap.querySelector('form.variations_form');
    const sizeName = normalizeAttributeKey(block.getAttribute('data-avo-size-attribute') || '');
    const sizeSelect = form?.querySelector(`select[name="${escapeName(sizeName)}"]`);
    const currentSize = sizeSelect ? slugify(sizeSelect.value) : '';
    let keepCurrent = false;
    block.querySelectorAll('[data-avo-size-value]').forEach((button) => {
      const value = button.getAttribute('data-avo-size-value') || '';
      const available = Boolean(visualMap[value] || visualMap[slugify(value)]);
      const isCurrent = Boolean(currentSize) && available && slugify(value) === currentSize;
      button.classList.toggle('is-unavailable', !available);
      button.classList.toggle('is-selected', isCurrent);
      button.setAttribute('aria-disabled', available ? 'false' : 'true');
      keepCurrent = keepCurrent || isCurrent;
    });
    // A size hidden from the buttons must not stay selected in the form, or it is added to the cart silently.
    if (sizeSelect && sizeSelect.value && !keepCurrent) {
      sizeSelect.value = '';
      sizeSelect.dispatchEvent(new Event('change', { bubbles: true }));
    }
  };

  const syncSelectionFromForm = (detailWrap) => {
    const form = detailWrap?.querySelector('form.variations_form');
    if (!form) return;
    const params = new URLSearchParams(window.location.search);
    const variationId = Number(params.get('variation_id') || 0);
    const urlAttributes = Array.from(params.entries()).reduce((accumulator, [key, value]) => {
      if (key.startsWith('attribute_')) {
        accumulator[normalizeAttributeKey(key)] = slugify(value);
      }
      return accumulator;
    }, {});

    const selectedSwatch = Array.from(detailWrap.querySelectorAll('.avo-product-swatches--detail .avo-product-swatch')).find((swatch) => {
      if (variationId && Number(swatch.getAttribute('data-avo-variation-id') || 0) === variationId) {
        return true;
      }

      if (!Object.keys(urlAttributes).length) {
        return false;
      }

      const visualKey = normalizeAttributeKey(swatch.getAttribute('data-avo-visual-attribute') || '');
      const urlValue = urlAttributes[visualKey];
      return Boolean(urlValue) && slugify(swatch.getAttribute('data-avo-visual-value') || '') === urlValue;
    }) || detailWrap.querySelector('.avo-product-swatches--detail .avo-product-swatch.is-selected')
      || detailWrap.querySelector('.avo-product-swatches--detail .avo-product-swatch[data-avo-default-option="true"]')
      || detailWrap.querySelector('.avo-product-swatches--detail .avo-product-swatch');

    if (selectedSwatch) {
      detailWrap.querySelectorAll('.avo-product-swatch').forEach((el) => {
        el.classList.remove('is-selected');
        el.setAttribute('aria-pressed', 'false');
      });

      selectedSwatch.classList.add('is-selected');
      selectedSwatch.setAttribute('aria-pressed', 'true');
      applyVariationToForm(form, getVariationById(form, selectedSwatch.getAttribute('data-avo-variation-id')), visualOnlyAttrs(selectedSwatch));
      updateSizes(detailWrap, selectedSwatch.getAttribute('data-avo-visual-value') || 'all');
      updateGalleryThumbs(detailWrap, selectedSwatch.getAttribute('data-avo-visual-value') || '');
      setMainImage(detailWrap, selectedSwatch.getAttribute('data-avo-swatch-image'));
      updateUrl(detailWrap);
      return;
    }

    params.forEach((value, key) => {
      if (key.startsWith('attribute_')) setSelectValue(form, key, value);
    });
    triggerWoo(form);
  };

  document.addEventListener('mouseover', (event) => {
    const swatch = event.target.closest('[data-avo-swatch-image]');
    const card = swatch?.closest(selectors.card);
    if (!swatch || !card || swatch.getAttribute('aria-disabled') === 'true') return;
    setMainImage(card, swatch.getAttribute('data-avo-swatch-image'), '', selectors.cardImage);
  });

  document.addEventListener('mouseout', (event) => {
    const swatch = event.target.closest('[data-avo-swatch-image]');
    const card = swatch?.closest(selectors.card);
    const img = card?.querySelector(selectors.cardImage);
    if (img?.dataset.avoOriginalSrc) fadeImage(img, img.dataset.avoOriginalSrc);
  });

  document.addEventListener('click', (event) => {
    const swatch = event.target.closest('[data-avo-swatch-image]');
    if (!swatch || swatch.getAttribute('aria-disabled') === 'true') return;
    // Card swatches (related products, upsells) are links and must not drive the main product form.
    if (!swatch.closest('.avo-product-swatches--detail')) return;
    const detailWrap = swatch.closest(selectors.detail);
    if (!detailWrap) return;
    event.preventDefault();
    detailWrap.querySelectorAll('.avo-product-swatch').forEach((el) => {
      el.classList.remove('is-selected');
      el.setAttribute('aria-pressed', 'false');
    });
    swatch.classList.add('is-selected');
    swatch.setAttribute('aria-pressed', 'true');
    setMainImage(detailWrap, swatch.getAttribute('data-avo-swatch-image'));
    const form = detailWrap.querySelector('form.variations_form');
    applyVariationToForm(form, getVariationById(form, swatch.getAttribute('data-avo-variation-id')), visualOnlyAttrs(swatch));
    updateSizes(detailWrap, swatch.getAttribute('data-avo-visual-value') || 'all');
    updateGalleryThumbs(detailWrap, swatch.getAttribute('data-avo-visual-value') || '');
    updateUrl(detailWrap);
  });

  document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-avo-size-value]');
    if (!button) return;
    event.preventDefault();
    if (button.classList.contains('is-unavailable') || button.getAttribute('aria-disabled') === 'true') return;
    const detailWrap = button.closest(selectors.detail);
    const block = button.closest('[data-avo-size-options]');
    const form = detailWrap?.querySelector('form.variations_form');
    if (!block || !form) return;
    block.querySelectorAll('[data-avo-size-value]').forEach((el) => el.classList.remove('is-selected'));
    button.classList.add('is-selected');
    setSelectValue(form, block.getAttribute('data-avo-size-attribute'), button.getAttribute('data-avo-size-value') || '');
    triggerWoo(form);
    updateUrl(detailWrap);
  });

  document.addEventListener('click', (event) => {
    const mainImageLink = event.target.closest('.single-product .woocommerce-product-gallery__image > a');
    if (!mainImageLink || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;

    const image = mainImageLink.querySelector('img');
    const imageUrl = mainImageLink.href || image?.currentSrc || image?.src;
    if (!imageUrl) return;

    // Stop WooCommerce/PhotoSwipe from following the image link into its fullscreen viewer.
    event.preventDefault();
    event.stopImmediatePropagation();
    openGalleryLightbox(imageUrl, image?.alt || '');
  }, true);

  // Phones and tablets: a thumbnail tap only changes the main image.
  const touchLayout = window.matchMedia('(hover: none), (max-width: 720px)');

  const selectThumb = (thumb) => {
    const gallery = thumb.closest(selectors.gallery) || thumb.closest(selectors.detail);
    gallery?.querySelectorAll('.avo-gallery-thumb').forEach((el) => el.classList.remove('is-selected'));
    thumb.classList.add('is-selected');
    setMainMedia(gallery, thumb.getAttribute('data-avo-gallery-image'), thumb.getAttribute('data-avo-gallery-full'), thumb.getAttribute('data-avo-gallery-type'));
  };

  document.addEventListener('click', (event) => {
    const thumb = event.target.closest('[data-avo-gallery-image]');
    if (!thumb || thumb.hidden) return;
    event.preventDefault();
    if (touchLayout.matches) {
      selectThumb(thumb);
      return;
    }
    openGalleryLightbox(
      thumb.getAttribute('data-avo-gallery-full') || thumb.getAttribute('data-avo-gallery-image'),
      thumb.querySelector('img')?.alt || '',
      thumb.getAttribute('data-avo-gallery-type') || 'image'
    );
  });

  document.addEventListener('mouseover', (event) => {
    const thumb = event.target.closest('[data-avo-gallery-image]');
    if (thumb && !thumb.hidden) selectThumb(thumb);
  });

  // Swipe left/right on the main image for the next/previous gallery item.
  let swipe = null;

  document.addEventListener('touchstart', (event) => {
    swipe = null;
    const holder = event.target.closest?.('.single-product .woocommerce-product-gallery__image');
    if (!holder || event.touches.length !== 1) return;
    const touch = event.touches[0];
    // The bottom strip of a video belongs to its seek bar.
    if (event.target.matches('video') && touch.clientY > event.target.getBoundingClientRect().bottom - 60) return;
    swipe = { holder, x: touch.clientX, y: touch.clientY };
  }, { passive: true });

  document.addEventListener('touchend', (event) => {
    if (!swipe) return;
    const { holder, x, y } = swipe;
    swipe = null;
    const dx = event.changedTouches[0].clientX - x;
    const dy = event.changedTouches[0].clientY - y;
    if (Math.abs(dx) < 40 || Math.abs(dx) < Math.abs(dy) * 1.5) return;
    const thumbs = Array.from(holder.closest(selectors.detail)?.querySelectorAll('[data-avo-gallery-image]') || [])
      .filter((thumb) => !thumb.hidden);
    if (thumbs.length < 2) return;
    const current = Math.max(0, thumbs.findIndex((thumb) => thumb.classList.contains('is-selected')));
    selectThumb(thumbs[(current + (dx < 0 ? 1 : -1) + thumbs.length) % thumbs.length]);
  }, { passive: true });

  document.addEventListener('touchcancel', () => { swipe = null; }, { passive: true });

  let galleryLightbox;
  let galleryLightboxImage;
  let galleryLightboxVideo;
  let galleryLightboxClose;

  const closeGalleryLightbox = () => {
    if (!galleryLightbox) return;
    galleryLightbox.classList.remove('is-open');
    galleryLightbox.setAttribute('aria-hidden', 'true');
    galleryLightboxImage.removeAttribute('src');
    galleryLightboxVideo.pause();
    galleryLightboxVideo.removeAttribute('src');
    galleryLightboxVideo.load();
    document.body.style.overflow = galleryLightbox.dataset.previousBodyOverflow || '';
  };

  const ensureGalleryLightbox = () => {
    if (galleryLightbox) return galleryLightbox;

    galleryLightbox = document.createElement('div');
    galleryLightbox.className = 'avo-gallery-lightbox';
    galleryLightbox.setAttribute('role', 'dialog');
    galleryLightbox.setAttribute('aria-modal', 'true');
    galleryLightbox.setAttribute('aria-hidden', 'true');
    galleryLightbox.innerHTML = '<div class="avo-gallery-lightbox__backdrop" aria-hidden="true"></div><div class="avo-gallery-lightbox__stage"><button class="avo-gallery-lightbox__close" type="button">&times;</button><img alt=""><video controls playsinline loop hidden></video></div>';
    document.body.appendChild(galleryLightbox);

    galleryLightboxImage = galleryLightbox.querySelector('img');
    galleryLightboxVideo = galleryLightbox.querySelector('video');
    galleryLightboxClose = galleryLightbox.querySelector('.avo-gallery-lightbox__close');
    galleryLightboxClose.setAttribute('aria-label', window.avoFrontend?.closeLabel || 'Close');

    galleryLightbox.addEventListener('click', (event) => {
      if (event.target === galleryLightbox || event.target.closest('.avo-gallery-lightbox__backdrop, .avo-gallery-lightbox__close')) {
        closeGalleryLightbox();
      }
    });

    return galleryLightbox;
  };

  const openGalleryLightbox = (imageUrl, imageAlt = '', type = 'image') => {
    if (!imageUrl) return;
    const lightbox = ensureGalleryLightbox();
    const isVideo = type === 'video';
    galleryLightboxImage.hidden = isVideo;
    galleryLightboxVideo.hidden = !isVideo;
    if (isVideo) {
      galleryLightboxVideo.src = imageUrl;
      const played = galleryLightboxVideo.play();
      if (played && typeof played.catch === 'function') played.catch(() => {});
    } else {
      galleryLightboxImage.src = imageUrl;
      galleryLightboxImage.alt = imageAlt;
    }
    lightbox.dataset.previousBodyOverflow = document.body.style.overflow || '';
    document.body.style.overflow = 'hidden';
    lightbox.classList.add('is-open');
    lightbox.setAttribute('aria-hidden', 'false');
    galleryLightboxClose.focus();
  };

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && galleryLightbox?.classList.contains('is-open')) {
      closeGalleryLightbox();
    }
  });

  // Product page details that follow the selection: price, selected option name and EAN.
  const followSelection = () => {
    const group = document.querySelector('.avo-product-swatches--detail');
    const selectedSwatch = () => group?.querySelector('.avo-product-swatch.is-selected');

    const bar = document.querySelector('[data-avo-selected-option]');
    if (bar && group) {
      const sync = () => {
        const swatch = selectedSwatch();
        const name = swatch ? (swatch.getAttribute('aria-label') || swatch.textContent.trim()) : '';
        const value = bar.querySelector('.avo-selected-option__value');
        if (value && value.textContent !== name) value.textContent = name;
        bar.hidden = !name;
      };
      new MutationObserver(sync).observe(group, { subtree: true, attributes: true, attributeFilter: ['class'] });
    }

    if (!window.jQuery) return;
    const body = window.jQuery(document.body);

    // The chosen variation's price, or the selected option's price before a variation is complete.
    const price = window.avoFrontend?.updatePrice ? document.querySelector('[data-avo-selected-price]') : null;
    if (price) {
      let current = null;
      const render = () => {
        const html = current?.price_html || selectedSwatch()?.getAttribute('data-avo-price-html') || '';
        if (html && price.innerHTML !== html) price.innerHTML = html;
      };
      body
        .on('found_variation', '.variations_form', (_event, variation) => {
          current = variation;
          render();
        })
        .on('reset_data hide_variation', '.variations_form', () => {
          current = null;
          render();
        });
      group?.addEventListener('click', () => window.setTimeout(render, 0));
    }

    const row = window.avoFrontend?.updateEan ? document.querySelector('[data-avo-ean]') : null;
    if (row) {
      const show = (variationEan) => {
        const ean = variationEan || row.getAttribute('data-avo-ean') || '';
        (row.querySelector('[data-avo-ean-value]') || row).textContent = ean;
        row.hidden = !ean;
      };
      body
        .on('found_variation', '.variations_form', (_event, variation) => show(variation?.avo_ean))
        .on('reset_data hide_variation', '.variations_form', () => show(''));
    }
  };
  followSelection();

  document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll(selectors.card).forEach((card) => {
      const selected = card.querySelector('.avo-product-swatches--card .avo-product-swatch.is-selected')
        || card.querySelector('.avo-product-swatches--card .avo-product-swatch[data-avo-default-option="true"]')
        || card.querySelector('.avo-product-swatches--card .avo-product-swatch');
      if (selected) {
        setCardDefaultImage(card, selected);
      }
    });

    const detailWrap = document.querySelector('.avo-product-swatches--detail')?.closest(selectors.detail)
      || document.querySelector(selectors.detail);
    const form = detailWrap?.querySelector('form.variations_form');
    if (!detailWrap || !form) return;
    form.querySelectorAll('.variations select').forEach((select) => select.closest('tr, .value')?.classList.add('avo-hidden-variation-row'));
    form.querySelector('.reset_variations')?.classList.add('avo-hidden-variation-reset');
    syncSelectionFromForm(detailWrap);
    const selected = detailWrap.querySelector('.avo-product-swatches--detail .avo-product-swatch.is-selected')
      || detailWrap.querySelector('.avo-product-swatches--detail .avo-product-swatch');
    if (selected) {
      applyVariationToForm(form, getVariationById(form, selected.getAttribute('data-avo-variation-id')), visualOnlyAttrs(selected));
      updateSizes(detailWrap, selected.getAttribute('data-avo-visual-value') || 'all');
      updateGalleryThumbs(detailWrap, selected.getAttribute('data-avo-visual-value') || '');
      setMainImage(detailWrap, selected.getAttribute('data-avo-swatch-image'));
      triggerWoo(form);
    }
  });
})();
