import { Controller } from "@hotwired/stimulus"

/** Keep only the selected mail provider's settings in the keyboard navigation order. */
class TenantEmailController extends Controller {
    static targets = ["mode", "field", "confirmation"]

    connect() {
        this.update()
    }

    changed() {
        this.update()
        this.confirmationTarget.open = true
    }

    update() {
        for (const field of this.fieldTargets) {
            field.hidden = !field.dataset.modes.split(" ").includes(this.modeTarget.value)
        }
    }
}

if (!window.Controllers) {
    window.Controllers = {}
}
window.Controllers["tenant-email"] = TenantEmailController
