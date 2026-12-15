import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    connect() {
        if (this.element.complete && !this.element.naturalWidth) {
            this.hide();
        }
    }

    hide() {
        this.element.hidden = true;
    }
}
