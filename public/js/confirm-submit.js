document.addEventListener('submit', function (event) {
    const checkedBox = event.target.querySelector('input[data-confirm]:checked');
    const message = event.target.dataset.confirm ?? checkedBox?.dataset.confirm;
    if (message !== undefined && confirm(message) === false) {
        event.preventDefault();
    }
});
