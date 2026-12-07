// How a skill level (beginner ... expert) is coloured, in one place for the employee's file and the "view all" page.
export const skillLevelClass = {
    beginner: 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300',
    intermediate: 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300',
    advanced: 'bg-indigo-100 text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-300',
    expert: 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
};

// How many of the four steps a level fills: the little bar next to the name.
export const skillLevelStep = { beginner: 1, intermediate: 2, advanced: 3, expert: 4 };
