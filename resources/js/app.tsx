import '../css/app.css';
import { createInertiaApp } from '@inertiajs/react';

void createInertiaApp({
    pages: './pages',
    title: (title) => (title ? `${title} | Poshora` : 'Poshora'),
    progress: { color: '#f6b21b', showSpinner: false },
});
