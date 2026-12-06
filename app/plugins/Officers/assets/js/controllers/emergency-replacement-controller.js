/**
 * Emergency Replacement (ER) forms - fills the Appoint ER and Promote ER modals from the clicked grid row.
 *
 * Targets: id, officeId, branchId, officeName, branchName, memberName, assignee, submitBtn (all optional)
 * Outlets: outlet-btn (the row buttons that open the modal)
 */

import { Controller } from "@hotwired/stimulus"

class OfficersEmergencyReplacement extends Controller {
    static targets = [
        "id", "officeId", "branchId", "officeName", "branchName", "memberName", "assignee", "submitBtn",
    ]
    static outlets = ["outlet-btn"]

    /** Copy the clicked row's data into the form. */
    fill(event) {
        const data = event.detail || {};
        if (this.hasIdTarget) this.idTarget.value = data.id ?? "";
        if (this.hasOfficeIdTarget) this.officeIdTarget.value = data.office_id ?? "";
        if (this.hasBranchIdTarget) this.branchIdTarget.value = data.branch_id ?? "";
        if (this.hasOfficeNameTarget) this.officeNameTarget.textContent = data.office_name ?? "";
        if (this.hasBranchNameTarget) this.branchNameTarget.textContent = data.branch_name ?? "";
        if (this.hasMemberNameTarget) this.memberNameTarget.textContent = data.member_name ?? "";
        if (this.hasAssigneeTarget) this.pointAssigneeAt(data.office_id);
        this.checkReadyToSubmit();
    }

    /** Search members eligible for this office, and drop any member picked for another row. */
    pointAssigneeAt(officeId) {
        const url = this.assigneeTarget.getAttribute("data-ac-url-value") || "";
        const parts = url.split("/");
        if (/^\d+$/.test(parts[parts.length - 1])) {
            parts.pop();
        }
        parts.push(String(officeId ?? ""));
        this.assigneeTarget.setAttribute("data-ac-url-value", parts.join("/"));
        const app = this.application;
        const picker = typeof app?.getControllerForElementAndIdentifier === "function"
            ? app.getControllerForElementAndIdentifier(this.assigneeTarget, "ac")
            : null;
        if (picker && typeof picker.clear === "function") {
            picker.clear();
        }
    }

    /** Submit is enabled once the form names its row, and a member when it asks for one. */
    checkReadyToSubmit() {
        if (!this.hasSubmitBtnTarget) return;
        let ready;
        if (this.hasAssigneeTarget) {
            const officeId = this.hasOfficeIdTarget ? parseInt(this.officeIdTarget.value, 10) : 0;
            ready = parseInt(this.assigneeTarget.value, 10) > 0 && officeId > 0;
        } else {
            ready = this.hasIdTarget && parseInt(this.idTarget.value, 10) > 0;
        }
        this.submitBtnTarget.disabled = !ready;
    }

    /** Disable submit until the form is filled. */
    submitBtnTargetConnected() {
        this.submitBtnTarget.disabled = true;
    }

    /** Listen to a row button. */
    outletBtnOutletConnected(outlet) {
        this.fillListener ??= this.fill.bind(this);
        outlet.addListener(this.fillListener);
    }

    /** Stop listening to a row button that left the page. */
    outletBtnOutletDisconnected(outlet) {
        if (this.fillListener) outlet.removeListener(this.fillListener);
    }
}

if (!window.Controllers) {
    window.Controllers = {};
}
window.Controllers["officers-emergency-replacement"] = OfficersEmergencyReplacement;
