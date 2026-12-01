import { Controller } from '@hotwired/stimulus';

/**
 * Glisser-déposer des cartes du tableau Kanban.
 *
 * Chaque carte porte son URL de mise à jour et un jeton CSRF. Le contrôleur
 * envoie le nouveau statut en POST, puis déplace la carte dans la colonne
 * cible. En cas d'échec, la carte revient à sa position d'origine.
 */
export default class extends Controller {
    static targets = ['column', 'dropzone', 'card', 'count', 'empty', 'error'];

    connect() {
        this.dragged = null;
        this.origin = null;
        this.highlighted = null;
        this.refreshCounts();
    }

    dragStart(event) {
        const card = event.target.closest('[data-kanban-target="card"]');

        if (!card || card.getAttribute('draggable') !== 'true') {
            event.preventDefault();

            return;
        }

        this.dragged = card;
        this.origin = card.closest('[data-kanban-target="dropzone"]');
        card.classList.add('opacity-50');

        if (event.dataTransfer) {
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', card.dataset.ticketId ?? '');
        }
    }

    dragEnd() {
        this.clearHighlight();

        if (this.dragged) {
            this.dragged.classList.remove('opacity-50', 'pointer-events-none');
        }

        this.dragged = null;
        this.origin = null;
    }

    dragOver(event) {
        const zone = event.target.closest('[data-kanban-target="dropzone"]');

        if (!zone || !this.dragged) {
            return;
        }

        event.preventDefault();

        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = 'move';
        }

        if (this.highlighted !== zone) {
            this.clearHighlight();
            zone.classList.add('ring-2', 'ring-primary/40', 'bg-primary/5');
            this.highlighted = zone;
        }
    }

    dragLeave(event) {
        const zone = event.target.closest('[data-kanban-target="dropzone"]');

        if (zone && !zone.contains(event.relatedTarget)) {
            zone.classList.remove('ring-2', 'ring-primary/40', 'bg-primary/5');

            if (this.highlighted === zone) {
                this.highlighted = null;
            }
        }
    }

    async drop(event) {
        const zone = event.target.closest('[data-kanban-target="dropzone"]');
        const card = this.dragged;

        if (!zone || !card) {
            return;
        }

        event.preventDefault();
        this.clearHighlight();

        const status = zone.dataset.status;
        const url = card.dataset.updateUrl;
        const token = card.dataset.token;

        if (!status || status === card.dataset.status || !url) {
            return;
        }

        const origin = this.origin;
        card.classList.add('pointer-events-none', 'opacity-60');

        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'application/json',
                },
                body: new URLSearchParams({ _token: token ?? '', status }),
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const payload = await response.json();

            const empty = zone.querySelector('[data-kanban-target="empty"]');
            if (empty) {
                zone.insertBefore(card, empty);
            } else {
                zone.appendChild(card);
            }

            card.dataset.status = payload.status ?? status;
            card.dataset.label = payload.label ?? status;
            this.hideError();
        } catch (error) {
            // La carte n'a pas bougé : on la remet simplement dans sa colonne.
            if (origin) {
                origin.appendChild(card);
            }

            this.showError('Le statut n\'a pas pu être modifié. Réessayez.');
        } finally {
            card.classList.remove('pointer-events-none', 'opacity-60', 'opacity-50');
            this.refreshCounts();
        }
    }

    refreshCounts() {
        this.columnTargets.forEach((column) => {
            const zone = column.querySelector('[data-kanban-target="dropzone"]');
            const count = column.querySelector('[data-kanban-target="count"]');
            const empty = column.querySelector('[data-kanban-target="empty"]');

            const total = zone ? zone.querySelectorAll('[data-kanban-target="card"]').length : 0;

            if (count) {
                count.textContent = String(total);
            }

            if (empty) {
                empty.classList.toggle('hidden', total > 0);
            }
        });
    }

    clearHighlight() {
        if (!this.highlighted) {
            return;
        }

        this.highlighted.classList.remove('ring-2', 'ring-primary/40', 'bg-primary/5');
        this.highlighted = null;
    }

    showError(message) {
        if (!this.hasErrorTarget) {
            return;
        }

        this.errorTarget.textContent = message;
        this.errorTarget.classList.remove('hidden');

        window.setTimeout(() => this.hideError(), 5000);
    }

    hideError() {
        if (!this.hasErrorTarget) {
            return;
        }

        this.errorTarget.classList.add('hidden');
    }
}
