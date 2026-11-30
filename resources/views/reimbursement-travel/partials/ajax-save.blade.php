{{--
  Saves a Travel form over AJAX so a server-side failure (upload over
  post_max_size, expired session, validation error, timeout ...) is shown in a
  modal and the page is NOT reloaded. A reload wipes every generated day card
  and every picked file; with 30-40 minutes of input on the page that is the
  "all my data disappeared on the last screen" report.

  Same behaviour as the block in create.blade.php (domestic create), reused by
  the forms that still did a classic POST. Needs jQuery and rtAlertModal() from
  the host page.

  Include with: @include('reimbursement-travel.partials.ajax-save', ['formId' => '...'])

  Registered AFTER reimbursement-duplicate-check.js has bound its own submit
  handler: that handler cancels the real submit, runs its checks, then
  re-fires submit via $form.trigger('submit'). This one only takes over when
  nothing earlier cancelled the event, so the request is sent exactly once.
--}}
<script>
(function () {
  $(function () {
    var $form = $('#{{ $formId }}');
    if (!$form.length || !window.FormData) {
      return;
    }
    var saving = false;
    var POST_MAX_LABEL = '{{ \App\Support\UploadLimits::postMaxBytes() > 0 ? round(\App\Support\UploadLimits::postMaxBytes() / 1048576, 1) . 'MB' : '' }}';

    function messageFromFailure(xhr) {
      var payload = xhr && xhr.responseJSON;
      if (payload && payload.errors) {
        var parts = [];
        $.each(payload.errors, function (_k, val) {
          if ($.isArray(val)) { parts.push.apply(parts, val); } else if (val) { parts.push(String(val)); }
        });
        if (parts.length) { return parts.join('\n'); }
      }
      if (payload && payload.message) { return String(payload.message) + '\nYour data is still on this page.'; }
      if (xhr && xhr.status === 419) { return 'Your login session has expired. Your data is still on this page: open the app in another tab, log in again, then press SUBMIT / DRAFT here again.'; }
      if (xhr && xhr.status === 413) { return 'The upload is too large for the server' + (POST_MAX_LABEL ? ' (limit ' + POST_MAX_LABEL + ' per save)' : '') + '. Your data is still on this page. Remove some files, or save as DRAFT first and add the rest from the draft.'; }
      if (xhr && xhr.status === 408) { return 'The upload was too slow and the server gave up waiting. Your data is still on this page; check your connection and try again, or remove some files.'; }
      return 'Something went wrong while saving (' + ((xhr && xhr.status) || 'no response') + '). Your data is still on this page; please try again.';
    }

    $form.on('submit.rtAjaxSave', function (e) {
      if (e.isDefaultPrevented() || saving) {
        return;
      }
      e.preventDefault();

      var formData = new FormData($form.get(0));
      var submitter = e.originalEvent && e.originalEvent.submitter;
      if (submitter && submitter.name) {
        formData.append(submitter.name, submitter.value || '');
      }

      var $buttons = $form.find('button[type="submit"], input[type="submit"]');
      saving = true;
      $buttons.prop('disabled', true);

      $.ajax({
        url: $form.attr('action'),
        type: 'POST',
        data: formData,
        processData: false,
        contentType: false,
        dataType: 'json'
      }).done(function (resp) {
        if (resp && resp.success) {
          // Leave the buttons disabled: the page is about to navigate away.
          window.location.href = resp.redirect_url || '{{ route('reimbursement-travel.index') }}';
          return;
        }
        saving = false;
        $buttons.prop('disabled', false);
        rtAlertModal((resp && resp.message) || 'Failed to save.', 'Failed to Save');
      }).fail(function (xhr) {
        saving = false;
        $buttons.prop('disabled', false);
        rtAlertModal(messageFromFailure(xhr), 'Failed to Save');
      });
    });
  });
})();
</script>
