/* Appointments: show the free times as soon as a date is picked. */
(function () {
    var date = document.getElementById("date");
    if (date) {
        date.addEventListener("change", function () {
            if (date.value) { document.getElementById("date-form").submit(); }
        });
    }
})();
