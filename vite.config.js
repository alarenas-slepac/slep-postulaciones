import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({

    server: {
        host: '127.0.0.1',
        port: 5173,
        hmr: { host: '127.0.0.1' },
    },

    plugins: [
        laravel({
            input: [
                'resources/scss/app.scss',
                'resources/js/app.js',
                'resources/css/slep-sidebar.css',
                'resources/js/account-verification.js',
                'resources/js/dotacion-disposicion.js',
                'resources/js/dotacion-vacante-cobertura.js',
                'resources/js/slep-listados.js',
                'resources/js/labores-esenciales.js',
                'resources/js/maternidad.js',
                'resources/js/reemplazo-modificacion-termino.js',
                'resources/js/postulante-ficha.js',
                'resources/js/postulante-perfil.js',
                'resources/js/padron-individual.js',
                'resources/js/dotacion-bloqueos.js',
                'resources/css/centro-operaciones.css',
                'resources/js/centro-operaciones.js',
                'resources/css/votaciones-publicas.css',
                'resources/js/votaciones-publicas.js',
                'resources/css/votaciones-admin.css',
                'resources/css/consulta-votacion.css',
                'resources/js/consulta-votacion-mapa.js',
                'resources/css/votaciones-resultados.css',
                'resources/js/votaciones-resultados.js',
                'resources/css/progreso-animado.css',
                'resources/js/progreso-animado.js',
                'resources/js/votaciones-admin.js',
                'resources/js/votaciones-admin-rutas.js',
                'resources/css/dotacion-establecimiento.css',
                'resources/js/dotacion-asignacion.js',
                'resources/js/dotacion-justificacion-destinos.js',
                'resources/js/dotacion-docente-asignaciones.js',
                'resources/css/whatsapp-admin.css',
                'resources/css/notification-events.css',
                'resources/css/pie-comparison.css',
                'resources/js/pie-comparison.js',
                'resources/js/whatsapp-admin.js',
                'resources/css/funcionario-consulta.css',
                'resources/js/funcionario-consulta.js',
            ],
            refresh: true,
        }),
    ],
});
