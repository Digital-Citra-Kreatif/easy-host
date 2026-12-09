// Sunrice loads this app bundle with its shared React, Inertia, and UI components.
const runtime = window.Sunrice;
const React = runtime.modules.react;
const { createElement: h, useMemo, useRef } = React;
const { Head, useForm } = runtime.modules['@inertiajs/react'];
const {
    Button, Card, CardContent, CardHeader, CardTitle, FormSections, Input, Label,
    PageHeader, Skeleton, useBreadcrumbs, useUnsavedChanges,
} = runtime.modules['@imajiner/admin-sdk/ui'];

function ZipField({ form, input, maxMb, optional = false }) {
    const id = 'easyhost-site-zip';
    const help = `${id}-help`;
    const error = form.errors.zip;
    const clear = () => {
        input.current.value = '';
        form.setData('zip', null);
        form.clearErrors('zip');
    };
    return h('div', { className: 'grid min-w-0 gap-2' },
        h(Label, { htmlFor: id }, optional ? 'Website ZIP (optional)' : 'Website ZIP'),
        h('div', { className: 'flex items-center gap-2' },
            h(Input, {
                id, ref: input, name: 'zip', type: 'file', accept: '.zip', disabled: form.processing,
                'aria-invalid': Boolean(error), 'aria-describedby': error ? `${help} ${id}-error` : help,
                onChange: (event) => {
                    form.clearErrors('zip');
                    form.setData('zip', event.currentTarget.files[0] ?? null);
                },
            }),
            form.data.zip && !form.processing && h(Button, {
                type: 'button', variant: 'ghost', size: 'sm', onClick: clear, className: 'shrink-0',
            }, 'Remove ZIP'),
        ),
        h('p', { id: help, className: 'text-sm text-muted-foreground' },
            `Upload a static site with index.html. Maximum ${maxMb} MB.`),
        error && h('p', { id: `${id}-error`, role: 'alert', className: 'text-sm text-destructive' }, error),
        form.progress && h('p', { role: 'status', className: 'text-sm text-muted-foreground' },
            `Uploading ZIP… ${form.progress.percentage ?? 0}%`),
    );
}

function checkSize(form, maxMb) {
    if (form.data.zip && form.data.zip.size > maxMb * 1024 * 1024) {
        form.setError('zip', `The ZIP must not exceed ${maxMb} MB.`);
        return false;
    }
    return true;
}


function CreateSite({ resource, sections, values, easyhostZip }) {
    const list = runtime.adminUrl(resource.path);
    const title = 'New site';
    useBreadcrumbs([{ label: resource.label, href: list }, { label: title }]);
    const form = useForm({ ...values, zip: null });
    const input = useRef(null);
    const customSubdomain = useRef(false);
    const sectionsWithWorkspaces = useMemo(() => sections.map((section) => ({
        ...section,
        fields: section.fields.map((field) => field.name === 'workspace'
            ? { ...field, type: 'select', searchable: true, options: easyhostZip.workspaces }
            : field),
    })), [sections, easyhostZip.workspaces]);

    function change(name, value) {
        if (name === 'subdomain') customSubdomain.current = true;
        if (name === 'name' && !customSubdomain.current) {
            const slug = String(value ?? '').normalize('NFKD').replace(/\p{M}/gu, '').toLowerCase()
                .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 63).replace(/-+$/, '');
            form.setData((data) => ({ ...data, name: value, subdomain: slug }));
        } else {
            form.setData(name, value);
        }
    }

    function save() {
        if (!form.processing && checkSize(form, easyhostZip.maxMb)) {
            form.post(form.data.zip ? easyhostZip.url : list);
        }
    }
    useUnsavedChanges(form.isDirty, save);

    return h('form', {
        className: 'flex max-w-5xl min-w-0 flex-1 flex-col gap-6',
        onSubmit: (event) => { event.preventDefault(); save(); },
    },
        h(Head, { title }),
        h(PageHeader, {
            title, back: { href: list, label: 'Back to sites' },
            actions: h(Button, { type: 'submit', disabled: form.processing }, form.processing ? 'Creating…' : 'Create site'),
        }),
        h(FormSections, {
            sections: sectionsWithWorkspaces, data: form.data, errors: form.errors, onChange: change,
            storageKey: `sunrice:resource:${resource.key}`,
        }),
        h(Card, null, h(CardContent, null, h(ZipField, { form, input, maxMb: easyhostZip.maxMb, optional: true }))),
    );
}

function EditSite({ easyhostZip, ...editorProps }) {
    // Keep the core editor, history cards, and their unsaved-change behavior intact.
    const Editor = useMemo(() => React.lazy(() => import(easyhostZip.editorUrl).catch(() => ({
        default: () => h(Card, null, h(CardContent, null,
            h('p', { role: 'alert', className: 'text-sm' }, 'The site editor could not load.'),
            h('a', { href: easyhostZip.standardEditorUrl, className: 'text-sm underline' }, 'Open the standard editor'),
        )),
    }))), [easyhostZip.editorUrl, easyhostZip.standardEditorUrl]);
    const form = useForm({ zip: null });
    const input = useRef(null);
    function upload(event) {
        event.preventDefault();
        if (form.processing || !form.data.zip || !checkSize(form, easyhostZip.maxMb)) return;
        form.post(easyhostZip.url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                input.current.value = '';
                form.reset('zip');
            },
        });
    }

    // site-zip.css puts the card in the editor's info-card column, under Preview and Deployments.
    // It waits for the editor's code in the same boundary, so it doesn't jump there once that loads.
    return h('div', { className: 'grid min-w-0 gap-6', 'data-easyhost-edit': '' },
        h(React.Suspense, { fallback: h(Skeleton, { className: 'h-48 w-full' }) },
            h(Editor, editorProps),
            h(Card, { className: 'w-full max-w-5xl min-w-0', 'data-easyhost-zip-card': '' },
                h(CardHeader, null, h(CardTitle, { role: 'heading', 'aria-level': 2 }, 'Upload a new build')),
                h(CardContent, null,
                    h('form', { className: 'grid gap-4', onSubmit: upload },
                        h(ZipField, { form, input, maxMb: easyhostZip.maxMb }),
                        h('p', { className: 'text-sm text-muted-foreground' }, 'Uploading uses the saved site settings. Unsaved edits are not included.'),
                        h('div', { className: 'flex justify-start' },
                            h(Button, { type: 'submit', disabled: form.processing || !form.data.zip },
                                form.processing ? 'Uploading…' : 'Upload ZIP'),
                        ),
                    ),
                ),
            ),
        ),
    );
}

runtime.registerPage('EasyHost/Sites/Edit', (props) => props.record
    ? h(EditSite, { ...props, key: props.record.key })
    : h(CreateSite, props));
