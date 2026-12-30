import { ExternalLink } from 'lucide-react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Separator } from '@/components/ui/separator';

export type PartnerMail = {
    id: number;
    from: string | null;
    subject: string | null;
    summary: string | null;
    category: string;
    received_at: string;
    done: boolean;
    web_link: string | null;
};

function received(value: string): string {
    return new Date(value).toLocaleString('de-AT', {
        day: '2-digit',
        month: '2-digit',
        year: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
    });
}

/**
 * Die zugeordneten E-Mails eines Kunden, Lieferanten oder Projekts auf
 * dessen Seite – so wie sie auf der Startseite zugeordnet sind.
 */
export function PartnerMails({
    mails,
    description = 'Zuletzt zugeordnete E-Mails aus dem Firmenpostfach',
    showSender = false,
    separator = true,
}: {
    mails: PartnerMail[];
    description?: string;
    showSender?: boolean;
    separator?: boolean;
}) {
    return (
        <>
            {separator && <Separator />}
            <section className="flex max-w-xl flex-col gap-3">
                <Heading
                    variant="small"
                    title="E-Mails"
                    description={description}
                />
                {mails.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        Noch keine zugeordneten E-Mails.
                    </p>
                )}
                {mails.length > 0 && (
                    <ul className="divide-y divide-sidebar-border/70 rounded-xl border border-sidebar-border/70 dark:divide-sidebar-border dark:border-sidebar-border">
                        {mails.map((mail) => (
                            <li
                                key={mail.id}
                                className={`flex min-w-0 flex-col gap-1 p-3 text-sm ${mail.done ? 'opacity-60' : ''}`}
                            >
                                <div className="flex items-baseline justify-between gap-3">
                                    <span className="min-w-0 font-medium break-words">
                                        {mail.subject || '(kein Betreff)'}
                                    </span>
                                    <time
                                        dateTime={mail.received_at}
                                        className="shrink-0 text-xs whitespace-nowrap text-muted-foreground"
                                    >
                                        {received(mail.received_at)}
                                    </time>
                                </div>
                                {showSender && mail.from && (
                                    <p className="break-words">
                                        von {mail.from}
                                    </p>
                                )}
                                {mail.summary && (
                                    <p className="line-clamp-2 break-words text-muted-foreground">
                                        {mail.summary}
                                    </p>
                                )}
                                <div className="flex flex-wrap items-center gap-2">
                                    <Badge variant="outline">
                                        {mail.category}
                                    </Badge>
                                    {mail.done && (
                                        <Badge variant="secondary">
                                            Erledigt
                                        </Badge>
                                    )}
                                    {mail.web_link && (
                                        <a
                                            href={mail.web_link}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="inline-flex items-center gap-1 text-xs text-muted-foreground underline-offset-2 hover:underline"
                                        >
                                            <ExternalLink className="size-3.5" />
                                            In Outlook öffnen
                                        </a>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </section>
        </>
    );
}
