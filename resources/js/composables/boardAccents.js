/**
 * The colours of the drag-and-drop boards (Designations > Categories set and Level set,
 * Departments > Ladder set). The server hands each category / level a colour name; this turns it
 * into the classes of its strip, tinted header, number badge and hover border.
 *
 * Full class strings, never built up from the name, so Tailwind can see them.
 */
export const ACCENTS = {
    blue: {
        bar: 'bg-blue-500',
        head: 'bg-blue-50/70 dark:bg-blue-900/20',
        num: 'bg-blue-100 text-blue-700 dark:bg-blue-900/50 dark:text-blue-300',
        hover: 'hover:border-blue-300 dark:hover:border-blue-700',
    },
    purple: {
        bar: 'bg-purple-500',
        head: 'bg-purple-50/70 dark:bg-purple-900/20',
        num: 'bg-purple-100 text-purple-700 dark:bg-purple-900/50 dark:text-purple-300',
        hover: 'hover:border-purple-300 dark:hover:border-purple-700',
    },
    green: {
        bar: 'bg-green-500',
        head: 'bg-green-50/70 dark:bg-green-900/20',
        num: 'bg-green-100 text-green-700 dark:bg-green-900/50 dark:text-green-300',
        hover: 'hover:border-green-300 dark:hover:border-green-700',
    },
    orange: {
        bar: 'bg-orange-500',
        head: 'bg-orange-50/70 dark:bg-orange-900/20',
        num: 'bg-orange-100 text-orange-700 dark:bg-orange-900/50 dark:text-orange-300',
        hover: 'hover:border-orange-300 dark:hover:border-orange-700',
    },
    yellow: {
        bar: 'bg-yellow-400',
        head: 'bg-yellow-50/70 dark:bg-yellow-900/20',
        num: 'bg-yellow-100 text-yellow-800 dark:bg-yellow-900/50 dark:text-yellow-300',
        hover: 'hover:border-yellow-300 dark:hover:border-yellow-700',
    },
};

/** The classes for a board's colour name (blue when the name is unknown). */
export const accentOf = (color) => ACCENTS[color] ?? ACCENTS.blue;
