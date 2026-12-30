// The editor of a post in the admin panel: SunEditor (MIT) on the textarea with data-editor. Without it the textarea stays, with the HTML.
document.addEventListener('DOMContentLoaded', () => {
    const area = document.querySelector('textarea[data-editor]');
    if (! area || ! window.SUNEDITOR) return;
    const config = JSON.parse(area.dataset.editor);
    const editor = SUNEDITOR.create(area, {
        plugins: SUNEDITOR.plugins,
        height: '34rem',
        buttonList: [
            ['undo', 'redo'], ['blockStyle'], ['bold', 'italic', 'underline', 'strike'], ['fontColor', 'backgroundColor'],
            ['align', 'list_bulleted', 'list_numbered', 'blockquote', 'hr'], ['link', 'image', 'video', 'table', 'template'], ['removeFormat'], ['codeView', 'fullScreen'],
        ],
        // the ready blocks and the classes that they use: config('blog.blocks'), a module can add its own
        template: { items: config.blocks },
        ...(config.classes ? { allowedClassName: config.classes } : {}),
        image: { uploadUrl: config.upload, uploadHeaders: { 'X-CSRF-TOKEN': config.token, Accept: 'application/json' }, createUrlInput: true },
    });
    area.form.addEventListener('submit', () => { area.value = editor.$.html.get(); });
});
