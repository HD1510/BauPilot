import { Head, Link, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { confirmDelete } from '@/lib/confirm-delete';

type Kind = 'sender' | 'keyword';

type MailRule = {
    id: number;
    kind: Kind;
    pattern: string;
    category: string;
};

type Props = {
    rules: MailRule[];
    categories: { value: string; label: string }[];
    builtin: { label: string; keywords: string[] }[];
};

const kindLabels: Record<Kind, string> = {
    sender: 'Absender enthält',
    keyword: 'Betreff oder Text enthält',
};

/**
 * Eigene Sortier-Regeln: welcher Absender oder welches Wort in welche
 * Kategorie gehört. Sie gelten vor der eingebauten Stichwortliste und
 * vor der KI.
 */
export default function InboxRules({ rules, categories, builtin }: Props) {
    const { data, setData, post, processing, errors, reset } = useForm<{
        kind: Kind;
        pattern: string;
        category: string;
    }>({ kind: 'sender', pattern: '', category: 'invoice' });

    const groups = categories
        .map((category) => ({
            ...category,
            rules: rules.filter((rule) => rule.category === category.value),
        }))
        .filter((group) => group.rules.length > 0);

    return (
        <>
            <Head title="Eigene Regeln" />
            <div className="flex h-full w-full max-w-2xl flex-1 flex-col gap-6 p-4">
                <Heading
                    title="Eigene Regeln für E-Mails"
                    description="Legen Sie fest, welche Absender und Wörter in welche Kategorie gehören. Ihre Regeln gelten immer zuerst – ob mit KI oder nach Stichwörtern sortiert wird."
                />

                <form
                    className="-mt-2 flex flex-col gap-3 rounded-xl border border-sidebar-border/70 p-4 dark:border-sidebar-border"
                    onSubmit={(event) => {
                        event.preventDefault();
                        post('/inbox/rules', {
                            preserveScroll: true,
                            onSuccess: () => reset('pattern'),
                        });
                    }}
                >
                    <Heading variant="small" title="Neue Regel" />
                    <div className="grid gap-3 sm:grid-cols-[14rem_1fr]">
                        <div className="grid gap-2">
                            <Label htmlFor="rule-kind">Worauf achten</Label>
                            <Select
                                value={data.kind}
                                onValueChange={(kind) =>
                                    setData('kind', kind as Kind)
                                }
                            >
                                <SelectTrigger id="rule-kind">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="sender">
                                        {kindLabels.sender}
                                    </SelectItem>
                                    <SelectItem value="keyword">
                                        {kindLabels.keyword}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="rule-pattern">
                                {data.kind === 'sender'
                                    ? 'Adresse, Domain oder Name'
                                    : 'Wort oder Wortfolge'}
                            </Label>
                            <Input
                                id="rule-pattern"
                                value={data.pattern}
                                placeholder={
                                    data.kind === 'sender'
                                        ? 'z. B. berger.at'
                                        : 'z. B. Lieferschein'
                                }
                                onChange={(event) =>
                                    setData('pattern', event.target.value)
                                }
                                required
                            />
                        </div>
                    </div>
                    <InputError message={errors.pattern ?? errors.kind} />
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="grid min-w-0 flex-1 gap-2">
                            <Label htmlFor="rule-category">
                                Gehört in die Kategorie
                            </Label>
                            <Select
                                value={data.category}
                                onValueChange={(category) =>
                                    setData('category', category)
                                }
                            >
                                <SelectTrigger id="rule-category">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {categories.map((category) => (
                                        <SelectItem
                                            key={category.value}
                                            value={category.value}
                                        >
                                            {category.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <Button type="submit" disabled={processing}>
                            <Plus className="size-4" />
                            Regel hinzufügen
                        </Button>
                    </div>
                    <InputError message={errors.category} />
                    <p className="text-sm text-muted-foreground">
                        {data.kind === 'sender'
                            ? 'Eine ganze Adresse (rechnung@berger.at) trifft nur diesen Absender, die Domain (berger.at) alle aus der Firma. Auch der angezeigte Name zählt (Baustoffe Berger).'
                            : 'Groß- und Kleinschreibung ist egal. Das Wort darf auch Teil eines längeren Wortes sein.'}{' '}
                        Offene E-Mails werden gleich neu eingeordnet.
                    </p>
                </form>

                <section className="flex flex-col gap-3">
                    <Heading
                        variant="small"
                        title={`Ihre Regeln (${rules.length})`}
                        description="Absender-Regeln gelten vor Wort-Regeln; treffen zwei zu, gewinnt die genauere (längere)."
                    />
                    {groups.map((group) => (
                        <div key={group.value} className="flex flex-col gap-1">
                            <p className="text-sm font-medium">{group.label}</p>
                            <ul className="divide-y divide-sidebar-border/70 rounded-xl border border-sidebar-border/70 dark:divide-sidebar-border dark:border-sidebar-border">
                                {group.rules.map((rule) => (
                                    <li
                                        key={rule.id}
                                        className="flex items-center justify-between gap-3 py-1.5 pr-1.5 pl-3 text-sm"
                                    >
                                        <span className="min-w-0 break-words">
                                            <span className="text-muted-foreground">
                                                {kindLabels[rule.kind]}
                                            </span>{' '}
                                            <span className="font-medium">
                                                {rule.pattern}
                                            </span>
                                        </span>
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            aria-label={`Regel „${rule.pattern}“ entfernen`}
                                            onClick={() =>
                                                confirmDelete(
                                                    `/inbox/rules/${rule.id}`,
                                                    `Regel „${rule.pattern}“ wirklich entfernen?`,
                                                )
                                            }
                                        >
                                            <Trash2 className="size-4" />
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ))}
                    {rules.length === 0 && (
                        <p className="rounded-xl border border-dashed border-sidebar-border/70 p-4 text-sm text-muted-foreground dark:border-sidebar-border">
                            Noch keine eigenen Regeln. Tipp: Wenn Sie auf der
                            Startseite die Kategorie einer E-Mail ändern, können
                            Sie dort gleich eine Regel für den Absender anlegen.
                        </p>
                    )}
                </section>

                <Separator />

                <details className="text-sm">
                    <summary className="cursor-pointer font-medium">
                        Was ohne eigene Regel schon erkannt wird
                    </summary>
                    <div className="mt-3 flex flex-col gap-2 text-muted-foreground">
                        <p>
                            Die eingebauten Stichwörter – von oben nach unten
                            geprüft, zuerst im Betreff, dann im Text. E-Mails
                            bekannter Kunden ohne Treffer landen unter „Kunden &
                            Projekte“, alles andere unter „Sonstiges“.
                        </p>
                        {builtin.map((group) => (
                            <p key={group.label}>
                                <span className="font-medium text-foreground">
                                    {group.label}:
                                </span>{' '}
                                {group.keywords.join(', ')}
                            </p>
                        ))}
                    </div>
                </details>

                <Link
                    href="/start"
                    className="text-sm text-muted-foreground underline underline-offset-2"
                >
                    Zurück zur Startseite
                </Link>
            </div>
        </>
    );
}

InboxRules.layout = () => ({
    breadcrumbs: [
        { title: 'Startseite', href: '/start' },
        { title: 'Eigene Regeln', href: '/inbox/rules' },
    ],
});
