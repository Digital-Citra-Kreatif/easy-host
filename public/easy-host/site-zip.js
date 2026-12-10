// Easy Host's site form (Create and Edit Site). Name, Subdomain and the ZIP upload sit in the main
// column; Workspace and Published sit in the sidebar, above the site's Preview and Deployments cards.
// Sunrice loads this app bundle with its shared React, Inertia, and UI components.
const runtime = window.Sunrice;
const { t } = runtime;
const React = runtime.modules.react;
const { createElement: h, Fragment, useMemo, useRef, useState } = React;
const { Head, Link, router, useForm } = runtime.modules['@inertiajs/react'];
const {
    Button, Card, CardContent, CardDescription, CardHeader, CardTitle, CollapsibleCard,
    Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
    FormSections, Input, Label, PageHeader, useBreadcrumbs, useUnsavedChanges,
} = runtime.modules['@imajiner/admin-sdk/ui'];

/** Fields shown in the sidebar, in this order. Every other field stays in the main column. */
const SIDEBAR_FIELDS = ['workspace', 'published'];

// Sunrice's resource editor layout: the form column, and a 20rem sidebar level with its first card.
const LAYOUT = 'flex flex-col gap-6 xl:flex-row xl:items-start';
const MAIN = 'flex max-w-5xl min-w-0 flex-1 flex-col gap-6';
const SIDEBAR = 'flex min-w-0 flex-col gap-6 xl:mt-16 xl:w-80 xl:shrink-0';

const icon = (className, ...paths) => h('svg', {
    xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor',
    strokeWidth: 2, strokeLinecap: 'round', strokeLinejoin: 'round', className, 'aria-hidden': true,
}, paths.map((d) => h('path', { key: d, d })));
const trashIcon = () => icon(undefined, 'M3 6h18', 'M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6', 'M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2', 'M10 11v6', 'M14 11v6');
const spinnerIcon = () => icon('animate-spin', 'M21 12a9 9 0 1 1-6.219-8.56');
const arrowIcon = () => icon('size-3.5', 'M5 12h14', 'm12 5 7 7-7 7');

/**
 * The form's sections for the two columns: the sidebar fields leave their section for a
 * "Settings" card. Workspace is a select of the user's workspaces (the relation select
 * needs the stock editor's context).
 */
function layOut(sections, workspaces) {
    const main = [];
    const side = [];
    for (const section of sections) {
        const fields = section.fields.map((field) => field.name === 'workspace'
            ? { ...field, type: 'select', searchable: true, options: workspaces }
            : field);
        const kept = fields.filter((field) => !SIDEBAR_FIELDS.includes(field.name));
        if (kept.length > 0) main.push({ ...section, fields: kept });
        side.push(...fields.filter((field) => SIDEBAR_FIELDS.includes(field.name)));
    }
    side.sort((a, b) => SIDEBAR_FIELDS.indexOf(a.name) - SIDEBAR_FIELDS.indexOf(b.name));

    return [main, side.length === 0 ? [] : [{
        kind: 'section', title: t('Settings'), description: null, columns: 1, fields: side.map((field) => ({ ...field, span: 1 })),
    }]];
}

/** The form's values, with the workspace as its option's value (a string). */
function formValues(values) {
    const workspace = values.workspace;

    return { ...values, workspace: workspace === null || workspace === undefined ? workspace : String(workspace) };
}

/** The values the server sent back after a save, or what was on screen (Sunrice's savedValues()). */
function savedValues(props, fallback) {
    const values = props?.values;

    return values !== null && typeof values === 'object' && !Array.isArray(values) ? values : fallback;
}

/** A confirm dialog like Sunrice's: `const [ask, dialog] = useConfirm()`; a null question runs at once. */
function useConfirm() {
    const [pending, setPending] = useState(null);
    const ask = (question, run, destructive = false) => {
        if (question === null) {
            run();
        } else {
            setPending({ question, run, destructive });
        }
    };
    const accept = () => {
        // A second click while the dialog closes finds nothing pending (as in Sunrice's useConfirm).
        if (!pending) return;
        const run = pending.run;
        setPending(null);
        run();
    };
    const dialog = h(Dialog, { open: pending !== null, onOpenChange: (open) => { if (!open) setPending(null); } },
        // Like Sunrice's AlertDialog: announced as an alert, and a click outside doesn't dismiss it.
        h(DialogContent, { showCloseButton: false, role: 'alertdialog', onInteractOutside: (event) => event.preventDefault() },
            h(DialogHeader, null,
                h(DialogTitle, null, t('Are you sure?')),
                h(DialogDescription, null, pending?.question),
            ),
            h(DialogFooter, null,
                h(Button, { type: 'button', variant: 'outline', onClick: () => setPending(null) }, t('Cancel')),
                h(Button, { type: 'button', variant: pending?.destructive ? 'destructive' : 'default', onClick: accept }, t('Continue')),
            ),
        ),
    );

    return [ask, dialog];
}

// The site's read-only cards (SiteResource::aside()), drawn like Sunrice's InfoCards.
const tones = { info: 'border-border bg-muted/40', warning: 'border-amber-500/40 bg-amber-500/5', danger: 'border-destructive/40 bg-destructive/5' };
const SHOWN = 5;

function dateTime(iso) {
    return iso ? new Date(iso).toLocaleString(document.documentElement.lang || undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '';
}

function EventList({ heading, empty, items }) {
    const [all, setAll] = useState(false);
    const shown = all ? items : items.slice(0, SHOWN);

    return h('div', { className: 'flex flex-col gap-2' },
        h('h3', { className: 'text-xs font-medium tracking-wide text-muted-foreground uppercase' }, heading),
        items.length === 0
            ? h('p', { className: 'text-sm text-muted-foreground' }, empty)
            : h('ul', { className: 'flex flex-col divide-y divide-border/60 text-sm' }, shown.map((item, i) => h('li', { key: i, className: 'flex flex-col gap-0.5 py-2 first:pt-0' },
                h('div', { className: 'flex items-baseline justify-between gap-3' },
                    h('span', { className: 'font-medium' }, item.label),
                    item.at && h('time', { dateTime: item.at, className: 'shrink-0 text-xs text-muted-foreground tabular-nums' }, dateTime(item.at)),
                ),
                item.meta && h('span', { className: 'text-xs break-words text-muted-foreground' }, item.meta),
            ))),
        items.length > SHOWN && h('button', {
            type: 'button', className: 'self-start text-xs font-medium text-muted-foreground hover:text-foreground', onClick: () => setAll(!all),
        }, all ? t('Show fewer') : t('Show :count more', { count: items.length - SHOWN })),
    );
}

function InfoBlock({ block }) {
    switch (block.type) {
        case 'notice':
            return h('div', { className: `rounded-md border p-3 text-sm ${tones[block.tone] ?? ''}` },
                h('p', { className: block.tone === 'danger' ? 'font-medium text-destructive' : 'font-medium' }, block.text),
                block.detail && h('p', { className: 'text-muted-foreground' }, block.detail),
            );
        case 'rows':
            return h('dl', { className: 'flex flex-col divide-y divide-border/60 text-sm' }, block.rows.map((row) => h('div', {
                key: row.label, className: 'flex items-baseline justify-between gap-4 py-2 first:pt-0 last:pb-0',
            },
                h('dt', { className: 'shrink-0 text-muted-foreground' }, row.label),
                h('dd', { className: 'min-w-0 text-right break-words tabular-nums' }, row.type === 'datetime' ? dateTime(row.value) : row.value),
            )));
        case 'list':
            return h(EventList, block);
        default:
            return null;
    }
}

function InfoCards({ cards }) {
    const [ask, dialog] = useConfirm();
    const [busy, setBusy] = useState(false);
    const press = (button) => ask(button.confirm, () => router.post(button.url, {}, {
        preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false),
    }));

    return h(Fragment, null, dialog, cards.map((card, i) => h(Card, { key: i, 'data-easyhost-info-card': '' },
        h(CardHeader, null,
            h(CardTitle, null, card.title),
            card.description && h(CardDescription, null, card.description),
        ),
        h(CardContent, { className: 'flex flex-col gap-4' },
            card.blocks.map((block, j) => h(InfoBlock, { key: j, block })),
            card.buttons.length > 0 && h('div', { className: 'grid gap-2' }, card.buttons.map((button) => h(Button, {
                key: button.url, type: 'button', variant: 'outline', size: 'sm', className: 'w-full', disabled: busy, onClick: () => press(button),
            }, button.label))),
            card.links.map((link) => h(Link, {
                key: link.url, href: link.url, className: 'inline-flex items-center gap-1 text-sm font-medium underline-offset-4 hover:underline',
            }, link.label, arrowIcon())),
        ),
    )));
}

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
        h(Label, { htmlFor: id }, optional ? t('Website ZIP (optional)') : t('Website ZIP')),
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
            }, t('Remove ZIP')),
        ),
        h('p', { id: help, className: 'text-sm text-muted-foreground' },
            t('Upload a static site with index.html. Maximum :size MB.', { size: maxMb })),
        error && h('p', { id: `${id}-error`, role: 'alert', className: 'text-sm text-destructive' }, error),
        form.progress && h('p', { role: 'status', className: 'text-sm text-muted-foreground' },
            t('Uploading ZIP… :percent%', { percent: form.progress.percentage ?? 0 })),
    );
}

function checkSize(form, maxMb) {
    if (form.data.zip && form.data.zip.size > maxMb * 1024 * 1024) {
        form.setError('zip', t('The ZIP must not exceed :size MB.', { size: maxMb }));
        return false;
    }
    return true;
}

/** The upload's card in the main column, folding like the form's own section cards. */
function UploadCard({ title, storageKey, hasErrors, children }) {
    return h('div', { 'data-easyhost-zip-card': '' },
        h(CollapsibleCard, { title, titleClassName: 'text-base', storageKey: `${storageKey}:${title}`, hasErrors }, children));
}

function CreateSite({ resource, sections, values, easyhostZip }) {
    const list = runtime.adminUrl(resource.path);
    const title = t('New :resource', { resource: resource.singularLabel.toLowerCase() });
    useBreadcrumbs([{ label: resource.label, href: list }, { label: title }]);
    const form = useForm({ ...formValues(values), zip: null });
    const input = useRef(null);
    const customSubdomain = useRef(false);
    const [main, side] = useMemo(() => layOut(sections, easyhostZip.workspaces), [sections, easyhostZip.workspaces]);
    const storageKey = `sunrice:resource:${resource.key}`;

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
            form.post(form.data.zip && easyhostZip.url ? easyhostZip.url : list, { onSuccess: () => form.setDefaults() });
        }
    }
    useUnsavedChanges(form.isDirty, save);

    return h('form', {
        className: LAYOUT,
        onSubmit: (event) => { event.preventDefault(); save(); },
    },
        h(Head, { title }),
        h('div', { className: MAIN, 'data-easyhost-main': '' },
            h(PageHeader, {
                title, back: { href: list, label: t('Back to :resource', { resource: resource.label.toLowerCase() }) },
                actions: h(Button, { type: 'submit', disabled: form.processing },
                    form.processing && spinnerIcon(), t('Create :resource', { resource: resource.singularLabel.toLowerCase() })),
            }),
            h(FormSections, { sections: main, data: form.data, errors: form.errors, onChange: change, storageKey }),
            easyhostZip.url && h(UploadCard, { title: t('Upload a build'), storageKey, hasErrors: Boolean(form.errors.zip) },
                h(ZipField, { form, input, maxMb: easyhostZip.maxMb, optional: true })),
        ),
        h('div', { className: SIDEBAR, 'data-easyhost-sidebar': '' },
            side.length > 0 && h(FormSections, { sections: side, data: form.data, errors: form.errors, onChange: change, storageKey }),
        ),
    );
}

function EditSite({ resource, record, sections, values, can, aside = [], easyhostZip }) {
    const base = runtime.adminUrl(resource.path);
    const title = record.title;
    useBreadcrumbs([{ label: resource.label, href: base }, { label: title }]);
    const [main, side] = useMemo(() => layOut(sections, easyhostZip.workspaces), [sections, easyhostZip.workspaces]);
    const saved = useMemo(() => formValues(values), [values]);
    const form = useForm(saved);
    const [ask, dialog] = useConfirm();
    const storageKey = `sunrice:resource:${resource.key}`;
    const change = (name, value) => form.setData(name, value);
    // A new build goes up on its own, with the saved settings: it never sends what's typed above.
    const upload = useForm({ zip: null });
    const input = useRef(null);
    // One request at a time: a save would cancel an upload in progress, and the other way round.
    const busy = form.processing || upload.processing;

    function save() {
        if (busy) return;
        form.put(`${base}/${record.key}`, {
            preserveScroll: true,
            // Saved: the server's values are the new data and baseline, as in Sunrice's editor.
            onSuccess: (page) => {
                const fresh = formValues(savedValues(page.props, form.data));
                form.setDefaults(fresh);
                form.setData(fresh);
            },
        });
    }
    useUnsavedChanges(form.isDirty, save);
    const remove = () => ask(t('Delete :title? This can\'t be undone.', { title }), () => router.delete(`${base}/${record.key}`), true);

    function sendZip() {
        if (busy || !upload.data.zip || !checkSize(upload, easyhostZip.maxMb)) return;
        upload.post(easyhostZip.url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                input.current.value = '';
                upload.reset('zip');
            },
        });
    }

    return h('form', {
        className: LAYOUT,
        onSubmit: (event) => { event.preventDefault(); save(); },
    },
        h(Head, { title }),
        dialog,
        h('div', { className: MAIN, 'data-easyhost-main': '' },
            h(PageHeader, {
                title,
                back: { href: base, label: t('Back to :resource', { resource: resource.label.toLowerCase() }) },
                actions: h(Fragment, null,
                    can.delete && h(Button, {
                        type: 'button', variant: 'outline', size: 'icon', className: 'text-destructive', 'aria-label': t('Delete :title', { title }), disabled: busy, onClick: remove,
                    }, trashIcon()),
                    h(Button, { type: 'submit', disabled: busy }, form.processing && spinnerIcon(), t('Save')),
                ),
            }),
            h(FormSections, { sections: main, data: form.data, saved, errors: form.errors, onChange: change, storageKey }),
            easyhostZip.url && h(UploadCard, { title: t('Upload a new build'), storageKey, hasErrors: Boolean(upload.errors.zip) },
                h('div', { className: 'grid gap-4' },
                    h(ZipField, { form: upload, input, maxMb: easyhostZip.maxMb }),
                    h('p', { className: 'text-sm text-muted-foreground' }, t('Uploading uses the saved site settings. Unsaved edits are not included.')),
                    h('div', { className: 'flex justify-start' },
                        h(Button, { type: 'button', onClick: sendZip, disabled: busy || !upload.data.zip },
                            upload.processing ? t('Uploading…') : t('Upload ZIP')),
                    ),
                ),
            ),
        ),
        h('div', { className: SIDEBAR, 'data-easyhost-sidebar': '' },
            side.length > 0 && h(FormSections, { sections: side, data: form.data, saved, errors: form.errors, onChange: change, storageKey }),
            h(InfoCards, { cards: aside }),
        ),
    );
}

runtime.registerPage('EasyHost/Sites/Edit', (props) => props.record
    ? h(EditSite, { ...props, key: props.record.key })
    : h(CreateSite, props));
