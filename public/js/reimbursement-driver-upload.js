window.DriverUpload = (function () {
  var MAX_WIDTH = 1280;
  var MAX_HEIGHT = 1280;
  var JPEG_QUALITY = 0.82;
  var PDF_ICON = 'https://cdn-icons-png.flaticon.com/512/337/337946.png';
  var ACCEPT_TYPES = 'image/*,.pdf,application/pdf';

  function scaleDimensions(width, height) {
    var w = width;
    var h = height;

    if (w > MAX_WIDTH) {
      h = Math.round(h * (MAX_WIDTH / w));
      w = MAX_WIDTH;
    }
    if (h > MAX_HEIGHT) {
      w = Math.round(w * (MAX_HEIGHT / h));
      h = MAX_HEIGHT;
    }

    return { width: w, height: h };
  }

  function setFileOnInput(input, file) {
    if (!input || !file) {
      return;
    }

    var dt = new DataTransfer();
    dt.items.add(file);
    input.files = dt.files;
  }

  function compressImageFile(file) {
    return new Promise(function (resolve) {
      if (!file || !file.type || file.type.indexOf('image/') !== 0) {
        resolve(file);
        return;
      }

      var reader = new FileReader();
      reader.onload = function (e) {
        var img = new Image();
        img.onload = function () {
          var dims = scaleDimensions(img.width, img.height);
          var canvas = document.createElement('canvas');
          canvas.width = dims.width;
          canvas.height = dims.height;

          var ctx = canvas.getContext('2d');
          ctx.drawImage(img, 0, 0, dims.width, dims.height);

          canvas.toBlob(function (blob) {
            if (!blob) {
              resolve(file);
              return;
            }

            var baseName = (file.name || 'upload').replace(/\.[^.]+$/, '');
            resolve(new File([blob], baseName + '.jpg', {
              type: 'image/jpeg',
              lastModified: Date.now()
            }));
          }, 'image/jpeg', JPEG_QUALITY);
        };
        img.onerror = function () {
          resolve(file);
        };
        img.src = e.target.result;
      };
      reader.onerror = function () {
        resolve(file);
      };
      reader.readAsDataURL(file);
    });
  }

  function captureFromVideo(videoElement) {
    return new Promise(function (resolve, reject) {
      var vw = videoElement.videoWidth || 1280;
      var vh = videoElement.videoHeight || 720;
      var dims = scaleDimensions(vw, vh);
      var canvas = document.createElement('canvas');
      canvas.width = dims.width;
      canvas.height = dims.height;

      var ctx = canvas.getContext('2d');
      ctx.drawImage(videoElement, 0, 0, dims.width, dims.height);

      canvas.toBlob(function (blob) {
        if (!blob) {
          reject(new Error('Failed to capture image'));
          return;
        }

        resolve(new File([blob], 'capture.jpg', {
          type: 'image/jpeg',
          lastModified: Date.now()
        }));
      }, 'image/jpeg', JPEG_QUALITY);
    });
  }

  function getCameraConstraints() {
    return {
      video: {
        facingMode: { ideal: 'environment' },
        width: { ideal: 1280 },
        height: { ideal: 720 }
      }
    };
  }

  function getRowIndex(row) {
    var $row = $(row);
    var explicit = $row.attr('data-row-index');
    if (explicit !== undefined && explicit !== '') {
      return parseInt(explicit, 10);
    }
    var $tbody = $row.closest('tbody');
    return $tbody.find('tr').index($row);
  }

  /** Nama input per baris dengan nomor baris diganti ke idx; nama lain dibiarkan. */
  function rowInputName(name, idx) {
    return name.replace(/^(attachments|keep_attachment_ids|keep_attachment_ids_present)\[\d+\]/, '$1[' + idx + ']');
  }

  function formRows() {
    return Array.prototype.slice.call(document.querySelectorAll('#dynamic_field tbody tr.fieldGroup'));
  }

  /**
   * toll[], amount[] dkk. otomatis bergeser saat sebuah baris dihapus, tapi
   * attachments[n] dan keep_attachment_ids[n] memakai nomor saat file dipasang.
   * Tanpa disamakan lagi, bukti baris berikutnya hilang atau pindah baris.
   */
  function reindexRows() {
    formRows().forEach(function (row, idx) {
      row.querySelectorAll('input[name^="attachments["], input[name^="keep_attachment_ids"]').forEach(function (input) {
        input.name = rowInputName(input.name, idx);
      });
    });
  }

  /** Hapus satu baris form beserta chip file-nya (Step 1 Entertainment), lalu rapikan nomor barisnya. */
  function removeRow(row) {
    var removed = formRows().indexOf($(row)[0]) + 1;
    if (!removed) {
      return;
    }
    $(row).remove();
    document.querySelectorAll('.et-top-evidence-item[data-row]').forEach(function (chip) {
      var rowNo = parseInt(chip.getAttribute('data-row'), 10);
      if (rowNo === removed) {
        chip.remove();
      } else if (rowNo > removed) {
        chip.setAttribute('data-row', String(rowNo - 1));
      }
    });
    reindexRows();
  }

  /**
   * Dipanggil tepat sebelum form terkirim. attachments_expected dipakai server
   * untuk tahu kalau ada file yang dibuang PHP (max_file_uploads).
   * @returns {boolean} false kalau jumlah file melebihi batas server.
   */
  function prepareSubmit(form) {
    reindexRows();
    var count = $(form).find('.pending-attachment-input').filter(function () {
      return this.files && this.files.length > 0;
    }).length;

    $(form).find('input[name="attachments_expected"]').remove();
    $('<input type="hidden" name="attachments_expected">').val(count).appendTo(form);

    var max = parseInt($(form).attr('data-max-files'), 10) || 0;
    if (max && count > max) {
      window.alert('Maksimal ' + max + ' file bukti per pengiriman (sekarang ' + count + '). '
        + 'Simpan sebagian dulu sebagai Draft, lalu tambahkan sisanya dari draft tersebut.');
      return false;
    }
    return true;
  }

  function getPreviewDivFromRow(row) {
    return $(row).find('[id^="preview_"]').first();
  }

  function appendAttachmentInput(row, rowIndex, file) {
    var $row = $(row);
    var $container = $row.find('.attachment-inputs').first();
    if (!$container.length) {
      $container = $('<div class="attachment-inputs" style="display:none;"></div>');
      $row.find('.file-proof').first().append($container);
    }

    var uid = 'att_' + Date.now() + '_' + Math.random().toString(36).slice(2, 8);
    var $input = $('<input type="file" class="pending-attachment-input">')
      .attr('name', 'attachments[' + rowIndex + '][]')
      .attr('data-uid', uid);
    setFileOnInput($input[0], file);
    $container.append($input);
    return uid;
  }

  function isPdfFile(file) {
    if (!file) {
      return false;
    }
    if (file.type === 'application/pdf') {
      return true;
    }
    var name = (file.name || '').toLowerCase();
    return name.slice(-4) === '.pdf';
  }

  function renderFilePreview(file, uid) {
    return new Promise(function (resolve) {
      var $wrap = $('<div class="pending-attachment-item" style="margin-top:6px; border:1px solid #d9d9d9; border-radius:6px; padding:6px;">')
        .attr('data-uid', uid);
      var $inner = $('<div style="display:flex; gap:6px; align-items:center;">');
      var $remove = $('<button type="button" class="btn btn-sm btn-danger remove-pending-attachment" style="margin-left:auto;">x</button>');

      if (file.type && file.type.indexOf('image/') === 0) {
        var reader = new FileReader();
        reader.onload = function (e) {
          var $img = $('<img>').attr({
            src: e.target.result,
            'data-preview-src': e.target.result
          }).addClass('preview-thumbnail').css({
            maxWidth: '55px',
            maxHeight: '55px',
            border: '2px solid #28a745',
            borderRadius: '5px',
            cursor: 'pointer'
          });
          // Thumbnail already had cursor:pointer styling but nothing was ever
          // bound to a click -- wrapped in a blob: URL link (same pattern the
          // PDF branch below already uses) so it actually opens full-size in
          // a new tab, exactly like clicking the PDF icon already does.
          var imageFullUrl = URL.createObjectURL(file);
          $inner.append(
            $('<a>').attr({ href: imageFullUrl, target: '_blank', title: 'Lihat gambar ukuran penuh' }).append($img)
          );
          $inner.append($remove);
          $wrap.append($inner);
          resolve($wrap);
        };
        // Without this the promise never settles when FileReader fails (a
        // locked, moved or unreadable file), and because the caller only
        // enables Submit/Draft in .then(), the buttons stay disabled forever
        // with "The button is disabled until a file is uploaded" still showing
        // even though the files are attached. Resolve with a placeholder so
        // the upload still counts; the hidden input carrying the real file is
        // created before this runs, so the attachment itself is unaffected.
        reader.onerror = function () {
          $inner.append(
            $('<span>').text(file.name || 'File').css({
              fontSize: '12px',
              maxWidth: '100px',
              overflow: 'hidden',
              textOverflow: 'ellipsis',
              whiteSpace: 'nowrap',
              display: 'inline-block'
            })
          );
          $inner.append($remove);
          $wrap.append($inner);
          resolve($wrap);
        };
        reader.readAsDataURL(file);
      } else if (isPdfFile(file)) {
        var fileURL = URL.createObjectURL(file);
        $inner.append(
          $('<a>').attr({
            href: fileURL,
            target: '_blank',
            title: 'Lihat PDF'
          }).append(
            $('<img>').attr({
              src: PDF_ICON,
              alt: 'PDF File'
            }).css({
              maxWidth: '40px',
              maxHeight: '40px',
              border: '2px solid #007bff',
              borderRadius: '5px'
            })
          )
        );
        $inner.append($('<span>').text(file.name || 'PDF').css({
          fontSize: '12px',
          maxWidth: '100px',
          overflow: 'hidden',
          textOverflow: 'ellipsis',
          whiteSpace: 'nowrap',
          display: 'inline-block'
        }));
        $inner.append($remove);
        $wrap.append($inner);
        resolve($wrap);
      } else {
        $inner.append($('<p style="color:red;">File tidak didukung</p>'));
        $inner.append($remove);
        $wrap.append($inner);
        resolve($wrap);
      }
    });
  }

  function removePendingPreview($item) {
    var $row = $item.closest('tr');
    var uid = $item.attr('data-uid');
    if (uid) {
      $row.find('.pending-attachment-input[data-uid="' + uid + '"]').remove();
    }
    $item.find('a[href^="blob:"]').each(function () {
      try {
        var href = $(this).attr('href');
        if (href) {
          URL.revokeObjectURL(href);
        }
      } catch (e) { /* ignore */ }
    });
    $item.remove();
    // Any chip rendered for this same file elsewhere (Entertainment's Step 1
    // list) must go too -- otherwise deleting the preview leaves the file
    // still listed up top, looking like it is still attached (Sep 2026
    // feedback: "saya apus preview, yg diatas masih ada").
    if (uid) {
      $('.et-top-evidence-item[data-uid="' + uid + '"]').remove();
    }
    if (window.ReimbursementOcrCheck) {
      $row.removeAttr(window.ReimbursementOcrCheck.STATUS_ATTR);
      $row.find('.ocr-check-badge').remove();
    }
  }

  var OCR_SUBMIT_SELECTORS = ['#action_button', '#action_button_draft', '#action_button_submit'];

  /**
   * OCR receipt verification (Gemini vision API): only active on pages that
   * load public/js/reimbursement-ocr-check.js (currently Entertainment) --
   * a no-op everywhere else, including Driver, which shares this file.
   */
  function formExcludeId($form) {
    var action = $form.attr('action') || '';
    var match = action.match(/\/(\d+)(?:[/?].*)?$/);
    return match ? match[1] : null;
  }

  function ocrCheckOptions($row) {
    var $form = $row.closest('form');
    return {
      row: $row,
      badgeContainer: getPreviewDivFromRow($row),
      submitSelectors: OCR_SUBMIT_SELECTORS,
      formScope: $form,
      excludeId: formExcludeId($form)
    };
  }

  function runOcrCheckForRow(row, file) {
    if (!window.ReimbursementOcrCheck) {
      return;
    }
    var $row = $(row);
    window.ReimbursementOcrCheck.verifyAndRender(
      Object.assign({ file: file }, ocrCheckOptions($row))
    );
  }

  function applyOcrBlockState() {
    if (window.ReimbursementOcrCheck && window.ReimbursementOcrCheck.hasBlockingMismatch()) {
      window.ReimbursementOcrCheck.toggleSubmitButtons(true, OCR_SUBMIT_SELECTORS);
    }
  }

  function enableSubmitButtons() {
    $('#action_button, #action_button_draft, #action_button_submit').prop('disabled', false);
    $('.warning-upload').hide();
    applyOcrBlockState();
  }

  /**
   * Tombol submit yang di-disable saat form submit tidak ikut terkirim di POST.
   * Simpan name/value ke hidden input saat klik agar aksi Submit/Draft tetap dikenali server.
   */
  function bindSubmitActionCapture(formSelector) {
    var $form = $(formSelector);
    if (!$form.length) {
      return;
    }

    $form.on('click', 'button[type="submit"][name]', function () {
      $form.find('input.driver-form-action').remove();
      $('<input type="hidden" class="driver-form-action">')
        .attr('name', this.name)
        .val(this.value || '1')
        .appendTo($form);
    });

    $form.on('submit', function (e) {
      // Another submit handler (duplicate-date/payment-type check, OCR
      // mismatch block) may have already called preventDefault() on this
      // same submit event to stop it going through. Disabling the buttons
      // anyway would leave the user unable to click Submit/Draft again --
      // the blocked check's popup would then only ever show once, since a
      // disabled button fires no further click/submit at all.
      // Checked inside the timeout so handlers that run after this one count too.
      setTimeout(function () {
        if (e.isDefaultPrevented()) {
          return;
        }
        $form.find(
          '#action_button, #action_button_draft, button[type="submit"][name="save"], button[type="submit"][name="save_draft"]'
        ).prop('disabled', true);
      }, 0);
    });
  }

  function processAndAppendFile(row, file) {
    return compressImageFile(file).then(function (processed) {
      var rowIndex = getRowIndex(row);
      var uid = appendAttachmentInput(row, rowIndex, processed);
      var previewDiv = getPreviewDivFromRow(row);
      return renderFilePreview(processed, uid).then(function ($el) {
        previewDiv.append($el);
        enableSubmitButtons();
        runOcrCheckForRow(row, processed);
        // uid exposed so a caller that renders its own chip elsewhere (e.g.
        // Entertainment's Step 1 list) can tie it to this exact attachment
        // and remove both together. Callers that ignore it are unaffected.
        processed.attachmentUid = uid;
        return processed;
      }).catch(function (err) {
        // The file IS attached by this point (appendAttachmentInput ran above),
        // so a failure to draw its thumbnail must not leave Submit/Draft
        // disabled -- that stranded the whole form with files visibly uploaded.
        if (window.console && console.warn) {
          console.warn('Preview failed, attachment kept:', err);
        }
        enableSubmitButtons();
        processed.attachmentUid = uid;
        return processed;
      });
    });
  }

  function resetPickerInput(input) {
    if (!input) {
      return;
    }
    input.value = '';
  }

  function bindAttachmentHandlers() {
    if (window.__driverUploadBound) {
      return;
    }
    window.__driverUploadBound = true;

    $(document).on('submit', '#sample_form', function (e) {
      if (!prepareSubmit(this)) {
        e.preventDefault();
      }
    });

    $('body').on('click', '.remove-pending-attachment', function () {
      removePendingPreview($(this).closest('.pending-attachment-item'));
    });

    $('body').on('click', '.addFile', function () {
      var btn = $(this);
      var row = btn.closest('tr');
      var fileInput = row.find('.file-input').first();

      fileInput.click();

      fileInput.off('change.driverUpload').on('change.driverUpload', function (event) {
        var file = event.target.files[0];
        if (!file) {
          return;
        }

        processAndAppendFile(row, file).then(function () {
          btn.find('i').removeClass('fa-upload').addClass('fa-check');
          resetPickerInput(fileInput[0]);
        });
      });
    });

    $('body').on('click', '.addCamera', function () {
      var btn = $(this);
      var row = btn.closest('tr');
      var cameraInput = row.find('.camera-input').first();

      if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        return;
      }

      navigator.mediaDevices.getUserMedia(getCameraConstraints())
        .then(function (stream) {
          $('#modalPhoto').modal('show');
          var videoElement = $('#videoElement')[0];
          videoElement.srcObject = stream;

          $('#captureButton').off('click.driverUpload').on('click.driverUpload', function () {
            captureFromVideo(videoElement).then(function (file) {
              return processAndAppendFile(row, file);
            }).then(function () {
              btn.find('i').removeClass('fa-camera').addClass('fa-check');
              stream.getTracks().forEach(function (track) { track.stop(); });
              $('#modalPhoto').modal('hide');
            }).catch(function (err) {
              console.error('Failed to capture image: ' + err);
            });
          });
        })
        .catch(function (err) {
          console.error('Error accessing webcam: ' + err);
        });
    });
  }

  if (typeof jQuery !== 'undefined') {
    $(function () {
      bindAttachmentHandlers();
    });
  }

  return {
    ACCEPT_TYPES: ACCEPT_TYPES,
    compressImageFile: compressImageFile,
    setFileOnInput: setFileOnInput,
    captureFromVideo: captureFromVideo,
    getCameraConstraints: getCameraConstraints,
    getRowIndex: getRowIndex,
    rowInputName: rowInputName,
    reindexRows: reindexRows,
    removeRow: removeRow,
    prepareSubmit: prepareSubmit,
    getPreviewDivFromRow: getPreviewDivFromRow,
    appendAttachmentInput: appendAttachmentInput,
    renderFilePreview: renderFilePreview,
    removePendingPreview: removePendingPreview,
    processAndAppendFile: processAndAppendFile,
    enableSubmitButtons: enableSubmitButtons,
    bindSubmitActionCapture: bindSubmitActionCapture,
    bindAttachmentHandlers: bindAttachmentHandlers
  };
})();
