(function () {
    $(function () {
        var form = $("#sb-booking-confirmation");
        var products = form.find(".sb-product");
        if (!form.length || form.data("live-pricing")) return;
        form.data("live-pricing", true);

        var summary = form.find("#sb-booking-price-summary");
        var status = form.find("#sb-equipment-price-status");
        var preview = form.find("[name=bf-equipment-preview]");
        var submit = form.find("[name=bf-submit]");
        var quantity = form.find("#sb-quantity");
        var alternateTimes = $("#sb-alternate-times");
        var alternateDate = $("#sb-alternate-date");
        var periodCheck = $("#sb-period-check");
        var periodChanging = false;

        alternateTimes.show().on("change", function () {
            var reload = $("#sb-reload-button");
            var url = new URL(reload.attr("href"), window.location.href);
            url.searchParams.set("te", this.value);
            reload.attr("href", url.toString());
            periodChanging = true;
            submit.prop("disabled", true);
            preview.hide();
            // Reload the same calendar dialog for the newly selected period.
            if ($("#squarebox-overlay").length) {
                reload.trigger("click");
            } else {
                window.location.href = url.toString();
            }
        });
        alternateDate.show().on("change", "input, select", function () {
            var url = new URL(periodCheck.attr("href"), window.location.href);
            ["ds", "de", "ts", "te"].forEach(function (key, i) {
                url.searchParams.set(key, alternateDate.find(["#sb-date-start-choice", "#sb-date-end-choice", "#sb-time-start-choice", "#sb-time-end-choice"][i]).val());
            });
            periodChanging = true;
            periodCheck.attr("href", url.toString()).show();
            submit.prop("disabled", true);
            preview.hide();
        });

        function participantFields() {
            form.find(".sb-player-name").each(function (index) {
                var visible = index + 2 <= Number(quantity.val());
                $(this).toggle(visible).find("input").prop("disabled", !visible);
            });
            form.find(".sb-player-names").toggle(Number(quantity.val()) > 1);
        }
        participantFields();

        var request;
        var revision = 0;

        preview.hide();
        products.add(quantity).on("change", function () {
            participantFields();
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
            if (products.length) url.searchParams.set("p", selection.join(",") || "0");
            if (quantity.length) url.searchParams.set("q", quantity.val());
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
                if (!periodChanging) submit.prop("disabled", false);
                $(window).trigger("squarebox.update");
            }).fail(failed);
        });

        // Prevent an implicit submit (e.g. Enter in a text field) while pricing is pending.
        form.on("submit", function (event) {
            if (periodChanging || (submit.prop("disabled") && !preview.is(":visible"))) event.preventDefault();
        });
    });
})();
