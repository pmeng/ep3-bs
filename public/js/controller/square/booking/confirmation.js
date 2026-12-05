(function () {
    $(function () {
        var form = $("#sb-booking-confirmation");
        var products = form.find(".sb-product");
        if (!products.length || form.data("live-pricing")) return;
        form.data("live-pricing", true);

        var summary = form.find("#sb-booking-price-summary");
        var status = form.find("#sb-equipment-price-status");
        var preview = form.find("[name=bf-equipment-preview]");
        var submit = form.find("[name=bf-submit]");
        var request;
        var revision = 0;

        preview.hide();
        products.on("change", function () {
            var currentRevision = ++revision;
            if (request) request.abort();

            var selection = [];
            products.each(function () {
                if (this.type === "checkbox" && !this.checked) return;
                if (Number(this.value) > 0) {
                    selection.push($(this).data("spid") + ":" + this.value);
                }
            });
            var url = new URL(form.attr("action"), window.location.href);
            url.searchParams.set("p", selection.join(",") || "0");
            url.searchParams.set("ajax", "true");

            submit.prop("disabled", true);
            preview.hide();
            summary.attr("aria-busy", "true");
            status.text("Preis wird aktualisiert …");

            function failed() {
                if (currentRevision !== revision) return;
                summary.attr("aria-busy", "false");
                status.text("Preis konnte nicht aktualisiert werden. Bitte aktualisieren Sie den Preis erneut.");
                preview.show();
                // A preview POST is safe and preserves the rest of the form.
            }

            request = $.ajax({
                url: url.toString(),
                method: "GET",
                dataType: "html",
                cache: false,
                timeout: 15000
            }).done(function (html) {
                if (currentRevision !== revision) return;
                var quotedDocument = new DOMParser().parseFromString(html, "text/html");
                var quotedForm = quotedDocument.getElementById("sb-booking-confirmation");
                var quotedSummary = quotedDocument.getElementById("sb-booking-price-summary");
                var token = quotedForm && quotedForm.querySelector("[name=bf-confirm]");
                if (!quotedForm || !quotedSummary || !token || !quotedForm.getAttribute("action")) {
                    failed();
                    return;
                }

                // Use precisely the server-priced selection for final confirmation.
                var action = new URL(quotedForm.getAttribute("action"), window.location.href);
                action.searchParams.delete("_");
                form.attr("action", action.toString());
                form.find("[name=bf-confirm]").val(token.value);
                summary.html(quotedSummary.innerHTML).attr("aria-busy", "false");
                status.empty();
                submit.prop("disabled", false);
                $(window).trigger("squarebox.update");
            }).fail(failed);
        });

        // Prevent an implicit submit (e.g. Enter in a text field) while pricing is pending.
        form.on("submit", function (event) {
            if (submit.prop("disabled") && !preview.is(":visible")) event.preventDefault();
        });
    });
})();
