import { createRouter, createWebHistory } from 'vue-router';
import SingleSearch from './pages/SingleSearch.vue';
import Upload from './pages/Upload.vue';
import Progress from './pages/Progress.vue';
import Review from './pages/Review.vue';
import Settings from './pages/Settings.vue';

const routes = [
    { path: '/', name: 'search', component: SingleSearch },
    { path: '/upload', name: 'upload', component: Upload },
    { path: '/progress', name: 'progress', component: Progress },
    { path: '/review', name: 'review', component: Review },
    { path: '/settings', name: 'settings', component: Settings },
];

export default createRouter({
    history: createWebHistory(),
    routes,
    linkActiveClass: 'nav-active',
});
