import { Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { Button } from '@/components/ui/button';

export type MonthNav = {
    value: string;
    label: string;
    previous: string;
    next: string;
    current: string;
};

/** Monat vor/zurück samt Sprung zum laufenden Monat. */
export function MonthSwitch({
    month,
    href,
}: {
    month: MonthNav;
    href: string;
}) {
    return (
        <div className="flex items-center gap-2">
            <Button variant="outline" size="icon" asChild>
                <Link
                    href={`${href}?month=${month.previous}`}
                    aria-label="Vorheriger Monat"
                    preserveScroll
                >
                    <ChevronLeft className="size-4" />
                </Link>
            </Button>
            <span className="min-w-32 text-center text-sm font-medium">
                {month.label}
            </span>
            <Button variant="outline" size="icon" asChild>
                <Link
                    href={`${href}?month=${month.next}`}
                    aria-label="Nächster Monat"
                    preserveScroll
                >
                    <ChevronRight className="size-4" />
                </Link>
            </Button>
            {month.value !== month.current && (
                <Button variant="outline" asChild>
                    <Link href={`${href}?month=${month.current}`}>
                        Dieser Monat
                    </Link>
                </Button>
            )}
        </div>
    );
}
