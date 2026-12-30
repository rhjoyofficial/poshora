import '../css/app.css';
import { createInertiaApp } from '@inertiajs/react';
import { Frame } from '@/kit/frame';

void createInertiaApp({
    pages: './pages',
    layout: () => Frame,
    title: (title) => (title ? `${title} | Poshora` : 'Poshora'),
    progress: { color: '#f6b21b', showSpinner: false },
});
