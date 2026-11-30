function initializeGalleryStudentOptions() {
  const selects = Array.from(document.querySelectorAll('select[data-gallery-student-options]'));
  if (!selects.length) return;

  function loadOptions(select, resetSelection) {
    const form = select.form;
    const houseSelect = form ? form.querySelector('select[name="houseId"]') : null;
    const houseId = houseSelect ? houseSelect.value : '';
    const requiresHouse = select.dataset.galleryRequireHouse === 'true';
    const placeholder = select.dataset.placeholder || 'Select student';
    const requestId = Number(select.dataset.sdsStudentsRequestId || 0) + 1;
    select.dataset.sdsStudentsRequestId = String(requestId);

    if (resetSelection) select.dataset.selectedId = '';
    if (requiresHouse && !houseId) {
      select.replaceChildren(new Option('Select house first', ''));
      select.disabled = true;
      return;
    }

    const selectedId = select.dataset.selectedId || (resetSelection ? '' : select.value);
    const endpoint = new URL(select.dataset.galleryStudentOptions, window.location.href);
    if (houseId) endpoint.searchParams.set('houseId', houseId);
    else endpoint.searchParams.delete('houseId');

    select.disabled = true;
    fetch(endpoint.toString(), {
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
      .then(function (response) {
        if (!response.ok) throw new Error('Student options request failed (HTTP ' + response.status + ').');
        return response.json();
      })
      .then(function (response) {
        if (!response.success || !Array.isArray(response.students)) {
          throw new Error(response.message || 'Student options response was invalid.');
        }
        if (select.dataset.sdsStudentsRequestId !== String(requestId)) return;

        select.replaceChildren(new Option(placeholder, ''));
        const studentIds = new Set();
        response.students.forEach(function (student) {
          studentIds.add(String(student.id));
          select.add(new Option(student.label, student.id));
        });
        if (select.dataset.galleryPreserveSelected === 'true' && selectedId && !studentIds.has(selectedId)) {
          select.add(new Option(select.dataset.selectedLabel || 'Current student', selectedId));
        }
        select.value = selectedId;
        if (!response.students.length && select.dataset.galleryPreserveSelected !== 'true') {
          select.add(new Option('No students found for this house', '', true, true));
        }
        select.disabled = false;
        select.dataset.selectedId = select.value;
      })
      .catch(function (error) {
        if (select.dataset.sdsStudentsRequestId !== String(requestId)) return;
        select.disabled = false;
        console.error('Unable to load gallery student options:', error);
        if (window.SDS && typeof window.SDS.toast === 'function') {
          window.SDS.toast('error', 'Student options could not be loaded. Please try again.');
        }
      });
  }

  function bindChange(select, handler) {
    if (window.jQuery) {
      window.jQuery(select)
        .off('change.galleryStudentOptions')
        .on('change.galleryStudentOptions', handler);
      return;
    }

    select.addEventListener('change', handler);
  }

  selects.forEach(function (select) {
    const form = select.form;
    const houseSelect = form ? form.querySelector('select[name="houseId"]') : null;
    if (houseSelect) {
      bindChange(houseSelect, function () {
        loadOptions(select, true);
      });
    }
    bindChange(select, function () {
      select.dataset.selectedId = select.value;
    });

    const modal = select.closest('.modal');
    if (modal) {
      modal.addEventListener('show.bs.modal', function () {
        loadOptions(select, false);
      });
    } else {
      loadOptions(select, false);
    }
  });
}

if (window.SDS && typeof window.SDS.onPageLoad === 'function') {
  window.SDS.onPageLoad(initializeGalleryStudentOptions);
} else {
  window.addEventListener('DOMContentLoaded', initializeGalleryStudentOptions);
}
