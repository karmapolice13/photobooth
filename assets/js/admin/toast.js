let toastTimeout;

// eslint-disable-next-line no-unused-vars
function openToast(msg, type = 'isSuccess', duration = 2000) {
    const $toast = $('.adminToast');
    $toast.removeClass('isSuccess isError isWarning').addClass('isActive ' + type);
    $toast.find('.headline').text(msg);
    $toast
        .find('.adminToast-icon')
        .toggleClass('fa-check', type === 'isSuccess')
        .toggleClass('fa-times', type === 'isError')
        .toggleClass('fa-triangle-exclamation', type === 'isWarning');

    clearTimeout(toastTimeout);
    toastTimeout = setTimeout(() => $toast.removeClass('isActive'), duration);
}
