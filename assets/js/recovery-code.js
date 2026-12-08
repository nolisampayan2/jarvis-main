const recoveryCode = document.querySelector('#saved-recovery-code');
const copyStatus = document.querySelector('#copy-recovery-status');

document.querySelector('#copy-recovery-code').addEventListener('click', async () => {
  try {
    await navigator.clipboard.writeText(recoveryCode.textContent.trim());
    copyStatus.textContent = 'Recovery code copied.';
  } catch {
    const range = document.createRange();
    range.selectNodeContents(recoveryCode);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
    copyStatus.textContent = 'Automatic copy is unavailable. Copy the selected code manually.';
  }
});
