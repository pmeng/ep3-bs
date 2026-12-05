(function () {
    $(document).ready(function () {
        var room = $("#bf-sid");
        var rows = $("#bf-equipment-options [data-equipment-room]");
        function showEquipment() {
            var visible = 0;
            rows.each(function () {
                var row = $(this);
                var show = Number(row.data("equipment-room")) === 0 || Number(row.data("equipment-room")) === Number(room.val());
                row.toggle(show);
                if (!show) {
                    row.find("input:checkbox").prop("checked", false);
                    row.find("select").val("0");
                } else {
                    visible++;
                }
            });
            $("#bf-equipment-empty").toggle(visible === 0);
        }
        room.on("change", showEquipment);
        showEquipment();
    });
})();
