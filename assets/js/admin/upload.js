/**
 * Checks the chosen files of the file uploader before they are sent.
 */
(function () {
    const form = document.getElementById('upload-form');
    const input = form.querySelector('input[type="file"]');
    const problems = document.getElementById('upload-problems');
    const limits = JSON.parse(form.dataset.limits);

    const findProblems = function (files) {
        const tooLarge = files.filter((file) => file.size > limits.fileSize);
        const messages = tooLarge.map((file) => file.name + ': ' + limits.fileTooLarge);
        if (files.length > limits.files) {
            messages.push(limits.tooManyFiles);
        }
        // 0 turns the limit off. The names and borders between the files count too.
        const total = files.reduce((sum, file) => sum + file.size + 1024, 0);
        if (tooLarge.length === 0 && limits.totalSize > 0 && total > limits.totalSize) {
            messages.push(limits.requestTooLarge);
        }

        return messages;
    };

    const check = function () {
        const messages = findProblems(Array.from(input.files));
        problems.textContent = messages.join('\n');
        problems.hidden = messages.length === 0;

        return messages.length === 0;
    };

    input.addEventListener('change', check);
    form.addEventListener('submit', function (event) {
        if (!check()) {
            event.preventDefault();
            return;
        }
        const loader = document.querySelector('.pageLoader');
        loader.querySelector('label').textContent = limits.uploading;
        loader.classList.add('isActive');
    });
    // The page can come back from the memory of the browser with the loader still visible.
    window.addEventListener('pageshow', () => document.querySelector('.pageLoader').classList.remove('isActive'));
})();
