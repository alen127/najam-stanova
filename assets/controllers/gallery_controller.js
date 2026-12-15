import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['strip', 'count', 'controls'];

    connect() {
        this.controlsTarget.hidden = false;
        this.update();
    }

    update() {
        const strip = this.stripTarget;
        this.index = Math.round(strip.scrollLeft / strip.clientWidth);
        this.countTarget.textContent = this.index + 1;
    }

    move({ params: { step } }) {
        const strip = this.stripTarget;
        const size = strip.children.length;
        strip.scrollLeft = ((this.index + step + size) % size) * strip.clientWidth;
    }
}
