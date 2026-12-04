<?php include 'header.php'; ?>
<?php
include "../config/dp.php";
$allBookings = [];
$sql = "SELECT * FROM pet_services_bookings";
$result = mysqli_query($conn, $sql);

if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $allBookings[] = $row;
    }
}
?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"/>
<div class="container">
<h2 class="title">&#128062; Find Nearby Pet Sitters</h2>
<div class="search-box">
<input type="text" id="searchCity" placeholder="Enter city or area">
<button onclick="searchCity()">Search</button>
</div>
<div id="mapStatus" class="map-status">Map is ready. Search a city or choose a service.</div>
<div class="main-layout">
<!-- MAP -->
<div id="map"></div>
<!-- SERVICES -->
<div class="services">
<div class="service-card">
<h3>&#127968; Home Pet Sitting</h3>
<div class="mini-calendar" id="calendar-home"></div>
<button class="btn-home" onclick="loadNearby('pet sitter')">Find Nearby Sitters</button>
<button class="btn-book" onclick="quickBook('pet sitter')">Book Pet Sitter</button>
</div>
<div class="service-card">
<h3>&#127969; Pet Boarding</h3>
<div class="mini-calendar" id="calendar-boarding"></div>
<button class="btn-board" onclick="loadNearby('pet boarding')">Find Boarding</button>
<button class="btn-book" onclick="quickBook('pet boarding')">Book Boarding</button>
</div>
</div>
</div>
</div>
<!-- BOOKING MODAL -->
<div id="bookingModal" class="modal">
<div class="modal-content">
<span class="close" onclick="closeModal()">&times;</span>
<h3 id="shopName"></h3>
<form onsubmit="submitBooking(event)">
<input type="text" name="name" placeholder="Your Name" required>
<input type="date" name="date" min="<?php echo date('Y-m-d'); ?>" required>
<input type="time" name="time" required>
<button type="submit">Confirm Booking</button>
</form>
</div>
</div>
<div id="sparkle">&#10024; Booking Confirmed &#10024;</div>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
let rawBookings = <?php echo json_encode($allBookings); ?>;
let bookings = {};
let calendarBookings = {};
rawBookings.forEach(b => {
    const serviceKey = normalizeServiceKey(b.service_type);
    const status = String(b.status || "Scheduled").toLowerCase();
    if (!serviceKey || status === "cancelled") return;

    const bookingTime = formatBookingTime(b.booking_time);
    let key = b.booking_date + "_" + serviceKey + "_" + bookingTime;
    bookings[key] = true;
    addBookingToCalendar(serviceKey, b.booking_date, bookingTime);
});
/* MAP */
let map = L.map('map', { preferCanvas: true }).setView([12.9716, 77.5946], 12);
let userMarker = null;
let userCircle = null;
let serviceMarkers = [];
const fallbackLocation = { lat: 12.9716, lon: 77.5946, accuracy: 180 };
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    updateWhenIdle: true,
    keepBuffer: 2
}).addTo(map);
function refreshMapLayout() {
    setTimeout(() => map.invalidateSize(), 60);
}
/* USER LOCATION */
function setUserLocation(lat, lon, accuracy) {
    map.setView([lat, lon], 14);
    let userIcon = L.icon({
        iconUrl: "https://maps.gstatic.com/mapfiles/ms2/micons/red-dot.png",
        iconSize: [32, 32]
    });
    if (userMarker) map.removeLayer(userMarker);
    if (userCircle) map.removeLayer(userCircle);
    userMarker = L.marker([lat, lon], { icon: userIcon }).addTo(map)
        .bindPopup('<span class="user-location-tag">Your Location</span>');
    userCircle = L.circle([lat, lon], {
        radius: Math.max(40, Math.min(accuracy || 120, 250)),
        color: "#d90429",
        fillColor: "#ef233c",
        fillOpacity: 0.14,
        weight: 2
    }).addTo(map);
    refreshMapLayout();
}
if (navigator.geolocation) {
    navigator.geolocation.getCurrentPosition(
        function(pos) {
            setUserLocation(pos.coords.latitude, pos.coords.longitude, pos.coords.accuracy);
        },
        function() {
            setUserLocation(fallbackLocation.lat, fallbackLocation.lon, fallbackLocation.accuracy);
        },
        { enableHighAccuracy: false, timeout: 1500, maximumAge: 600000 }
    );
} else {
    setUserLocation(fallbackLocation.lat, fallbackLocation.lon, fallbackLocation.accuracy);
}
function searchCity() {
    let city = document.getElementById("searchCity").value.trim();
    if (!city) {
        alert("Please enter a city or area.");
        return;
    }
    fetch(`https://nominatim.openstreetmap.org/search?format=json&q=${encodeURIComponent(city)}`)
        .then(res => res.json())
        .then(data => {
            if (data.length > 0) {
                const lat = parseFloat(data[0].lat);
                const lon = parseFloat(data[0].lon);
                setUserLocation(lat, lon, 120);
            } else {
                alert("Location not found.");
            }
        })
        .catch(() => {
            alert("Unable to search location right now.");
        });
}
let selectedService = "";
let selectedShop = "";
let blueIcon = L.icon({ iconUrl: "https://maps.gstatic.com/mapfiles/ms2/micons/blue-dot.png", iconSize: [32, 32] });
function setMapStatus(message) {
    const status = document.getElementById("mapStatus");
    if (status) status.innerText = message;
}
function clearServiceMarkers() {
    serviceMarkers.forEach(m => map.removeLayer(m));
    serviceMarkers = [];
}
function serviceLabel(service) {
    return normalizeServiceKey(service) === "pet sitter" ? "Pet Sitter" : "Pet Boarding";
}

function normalizeServiceKey(service) {
    const value = String(service || "").toLowerCase();
    if (value.includes("boarding")) return "pet boarding";
    if (value.includes("sitter") || value.includes("sitting") || value.includes("home_sitting")) return "pet sitter";
    return "";
}

function formatBookingTime(time) {
    const parts = String(time || "").split(":");
    if (parts.length < 2) return String(time || "");
    return `${parts[0]}:${parts[1]}`;
}

function addBookingToCalendar(service, date, time) {
    if (!calendarBookings[service]) {
        calendarBookings[service] = {};
    }
    if (!calendarBookings[service][date]) {
        calendarBookings[service][date] = [];
    }
    const displayTime = formatBookingTime(time);
    if (displayTime && !calendarBookings[service][date].includes(displayTime)) {
        calendarBookings[service][date].push(displayTime);
    }
}

function getInitialCalendarDate(service) {
    const todayKey = new Date().toISOString().slice(0, 10);
    const dates = Object.keys(calendarBookings[service] || {}).sort();
    const nextBookedDate = dates.find(date => date >= todayKey);
    return nextBookedDate ? new Date(nextBookedDate + "T00:00:00") : new Date();
}

const NEARBY_RADIUS_METERS = 25000;
const FAR_RADIUS_METERS = 75000;
const NEARBY_RADIUS_KM = NEARBY_RADIUS_METERS / 1000;
const LOCAL_DISPLAY_RADIUS_KM = 8;

function escapeHtml(value) {
    return String(value || "")
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#039;");
}

function normalizeMapPlace(place, service) {
    const lat = place.lat ?? (place.center ? place.center.lat : null);
    const lon = place.lon ?? (place.center ? place.center.lon : null);
    if (!lat || !lon) return null;

    const tags = place.tags || {};
    const name = tags.name || (place.display_name ? place.display_name.split(",")[0] : serviceLabel(service));
    const addressParts = [
        tags["addr:housenumber"],
        tags["addr:street"],
        tags["addr:suburb"],
        tags["addr:city"]
    ].filter(Boolean);
    const address = tags["addr:full"] || addressParts.join(", ") || place.display_name || "Address not available";
    return {
        lat: parseFloat(lat),
        lon: parseFloat(lon),
        name,
        address,
        key: place.place_id || place.id || `${lat}_${lon}_${name}`
    };
}

function uniqueSortedPlaces(rawPlaces, service, center, minKm, maxKm) {
    const seen = {};
    return rawPlaces
        .map(place => normalizeMapPlace(place, service))
        .filter(Boolean)
        .filter(place => {
            if (seen[place.key]) return false;
            seen[place.key] = true;
            const km = distanceInKm(center.lat, center.lng, place.lat, place.lon);
            return km > minKm && km <= maxKm;
        })
        .sort((a, b) =>
            distanceInKm(center.lat, center.lng, a.lat, a.lon) -
            distanceInKm(center.lat, center.lng, b.lat, b.lon)
        );
}

function samplePlaceNames(service) {
    return service === "pet sitter"
        ? [
            "Happy Paws Home Sitter",
            "Cozy Tails Pet Care",
            "PawPal Verified Sitter",
            "Friendly Fur Companion",
            "Daily Walks Pet Helper",
            "Home Comfort Pet Sitting"
        ]
        : [
            "Happy Paws Boarding",
            "Cozy Kennel Stay",
            "PawPal Pet Hostel",
            "Friendly Fur Boarding",
            "Safe Stay Pet Care",
            "Home Away Boarding"
        ];
}

function sampleNearbyPlaces(service, center) {
    const names = samplePlaceNames(service);
    const offsets = [
        [0.006, 0.004],
        [-0.007, 0.005],
        [0.009, -0.006],
        [-0.010, -0.004],
        [0.013, 0.008],
        [-0.014, 0.010]
    ];

    return names.map((name, index) => ({
        lat: center.lat + offsets[index][0],
        lon: center.lng + offsets[index][1],
        name,
        address: "Sample nearby listing",
        key: `sample_${service}_${index}`,
        sample: true
    }));
}

function mergeSamplePlaces(realPlaces, service, center) {
    const localRealPlaces = realPlaces.filter(place =>
        distanceInKm(center.lat, center.lng, place.lat, place.lon) <= LOCAL_DISPLAY_RADIUS_KM
    );
    const samples = sampleNearbyPlaces(service, center);
    const combined = [...samples, ...localRealPlaces];
    const seen = {};

    return combined
        .filter(place => {
            if (seen[place.key]) return false;
            seen[place.key] = true;
            return true;
        })
        .sort((a, b) =>
            distanceInKm(center.lat, center.lng, a.lat, a.lon) -
            distanceInKm(center.lat, center.lng, b.lat, b.lon)
        )
        .slice(0, 12);
}

function renderServicePlaces(places, service, center, farResult) {
    clearServiceMarkers();
    const bounds = [[center.lat, center.lng]];
    places.forEach((place, index) => {
        const km = distanceInKm(center.lat, center.lng, place.lat, place.lon);
        const popupId = `book-place-${Date.now()}-${index}`;
        const marker = L.marker([place.lat, place.lon], { icon: blueIcon }).addTo(map);
        serviceMarkers.push(marker);
        bounds.push([place.lat, place.lon]);
        marker.bindPopup(`
            <h4 class="pet-location-tag">${escapeHtml(place.name)}</h4>
            <p>&#11088; ${(4.2 + (index % 5) * 0.1).toFixed(1)} Rating</p>
            <p>${escapeHtml(place.address)}</p>
            <p>${place.sample ? "Sample nearby option" : (farResult ? "Farther option" : "Nearby option")}: ${km.toFixed(1)} km away</p>
            <p>Cost: &#8377;300/hr</p>
            <button id="${popupId}" type="button">Book</button>
        `);
        marker.on("popupopen", function() {
            const button = document.getElementById(popupId);
            if (button) button.onclick = () => openBooking(place.name, service);
        });
    });

    if (bounds.length) {
        map.fitBounds(bounds, { padding: [45, 45], maxZoom: 14 });
    }
    refreshMapLayout();
}

function buildOverpassQuery(service, center, radiusMeters) {
    const namePattern = service === "pet sitter"
        ? "(pet|dog|cat|sitter|sitting|care|walker|boarding|kennel|veterinary|vet)"
        : "(pet|dog|cat|boarding|board|kennel|hostel|hotel|care|veterinary|vet)";

    return `
[out:json][timeout:30];
(
  node(around:${radiusMeters},${center.lat},${center.lng})["name"~"${namePattern}",i];
  way(around:${radiusMeters},${center.lat},${center.lng})["name"~"${namePattern}",i];
  relation(around:${radiusMeters},${center.lat},${center.lng})["name"~"${namePattern}",i];
  node(around:${radiusMeters},${center.lat},${center.lng})["shop"="pet"];
  way(around:${radiusMeters},${center.lat},${center.lng})["shop"="pet"];
  relation(around:${radiusMeters},${center.lat},${center.lng})["shop"="pet"];
  node(around:${radiusMeters},${center.lat},${center.lng})["amenity"="veterinary"];
  way(around:${radiusMeters},${center.lat},${center.lng})["amenity"="veterinary"];
  relation(around:${radiusMeters},${center.lat},${center.lng})["amenity"="veterinary"];
  node(around:${radiusMeters},${center.lat},${center.lng})["animal_boarding"];
  way(around:${radiusMeters},${center.lat},${center.lng})["animal_boarding"];
  relation(around:${radiusMeters},${center.lat},${center.lng})["animal_boarding"];
);
out center 100;`;
}

function searchOverpassPlaces(service, center, radiusMeters, minKm, maxKm) {
    return fetchJsonSafe("https://overpass-api.de/api/interpreter", {
        method: "POST",
        body: buildOverpassQuery(service, center, radiusMeters),
        headers: { "Content-Type": "text/plain;charset=UTF-8" }
    }, 18000).then(data => {
        const raw = (data && data.elements) ? data.elements : [];
        return uniqueSortedPlaces(raw, service, center, minKm, maxKm);
    });
}

function searchNominatimPlaces(service, center) {
    const queryList = service === "pet sitter"
        ? ["pet sitter", "pet sitting", "dog sitter", "pet care", "pet services", "dog walker"]
        : ["pet boarding", "pet hostel", "kennel", "dog boarding", "pet hotel"];

    return fetchJsonSafe(`https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=${center.lat}&lon=${center.lng}`)
        .then(reverseData => {
            const addr = (reverseData && reverseData.address) ? reverseData.address : {};
            const areaName = addr.city || addr.town || addr.village || addr.state || "";
            const allQueries = areaName
                ? [...queryList.map(q => `${q} in ${areaName}`), ...queryList]
                : queryList;

            return Promise.all(
                allQueries.map(q =>
                    fetchJsonSafe(`https://nominatim.openstreetmap.org/search?format=jsonv2&q=${encodeURIComponent(q)}&limit=15`)
                        .then(r => Array.isArray(r) ? r : [])
                )
            );
        })
        .then(allData => uniqueSortedPlaces(allData.flat(), service, center, 0, NEARBY_RADIUS_KM));
}

function findFarRealPlaces(service, center) {
    return searchOverpassPlaces(service, center, FAR_RADIUS_METERS, NEARBY_RADIUS_KM, FAR_RADIUS_METERS / 1000)
        .then(places => places.slice(0, 20));
}
function offerFarRealPlaces(service, center) {
    setMapStatus(`No nearby results found within ${NEARBY_RADIUS_KM} km.`);
    const shouldSearchFar = confirm(
        `No nearby ${serviceLabel(service).toLowerCase()} shops/services were found within ${NEARBY_RADIUS_KM} km. ` +
        `Do you want to search farther for real shops/services?`
    );
    if (!shouldSearchFar) {
        setMapStatus("No nearby results found. Farther search was cancelled.");
        return;
    }

    setMapStatus("Searching farther real shops/services...");
    findFarRealPlaces(service, center).then(places => {
        if (!places.length) {
            setMapStatus("No farther real shops/services were found.");
            alert("No nearby or farther real shops/services were found for this service.");
            return;
        }
        renderServicePlaces(places, service, center, true);
        setMapStatus(`Showing ${places.length} farther real shops/services.`);
    }).catch(() => {
        setMapStatus("Farther real shops/services could not be loaded.");
        alert("No nearby locations found. Farther real shops/services could not be loaded right now.");
    });
}
function distanceInKm(aLat, aLon, bLat, bLon) {
    const toRad = v => (v * Math.PI) / 180;
    const R = 6371;
    const dLat = toRad(bLat - aLat);
    const dLon = toRad(bLon - aLon);
    const s1 = Math.sin(dLat / 2);
    const s2 = Math.sin(dLon / 2);
    const x = s1 * s1 + Math.cos(toRad(aLat)) * Math.cos(toRad(bLat)) * s2 * s2;
    return 2 * R * Math.atan2(Math.sqrt(x), Math.sqrt(1 - x));
}
function fetchJsonSafe(url, options = {}, timeoutMs = 12000) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeoutMs);
    const requestOptions = Object.assign({}, options, { signal: controller.signal });
    return fetch(url, requestOptions)
        .then(res => res.ok ? res.json() : null)
        .catch(() => null)
        .finally(() => clearTimeout(timer));
}
function loadNearby(service) {
    selectedService = service;
    clearServiceMarkers();
    refreshMapLayout();
    const center = userMarker ? userMarker.getLatLng() : map.getCenter();
    const samplePlaces = sampleNearbyPlaces(service, center);
    renderServicePlaces(samplePlaces, service, center, false);
    setMapStatus(`Showing fast sample nearby ${serviceLabel(service).toLowerCase()} listings. Checking real map data...`);

    searchOverpassPlaces(service, center, NEARBY_RADIUS_METERS, 0, NEARBY_RADIUS_KM)
        .then(places => {
            if (places.length) return places;
            setMapStatus("Sample listings shown. Checking city search...");
            return searchNominatimPlaces(service, center);
        })
        .then(places => {
            if (!places.length) {
                setMapStatus(`Showing ${samplePlaces.length} sample nearby ${serviceLabel(service).toLowerCase()} listings.`);
                return;
            }
            const visiblePlaces = mergeSamplePlaces(places, service, center);
            renderServicePlaces(visiblePlaces, service, center, false);
            setMapStatus(`Showing ${visiblePlaces.length} nearby ${serviceLabel(service).toLowerCase()} listings.`);
        })
        .catch(() => {
            setMapStatus(`Showing ${samplePlaces.length} sample nearby ${serviceLabel(service).toLowerCase()} listings.`);
        });
}
function openBooking(name, service = "") {
    if (service) {
        selectedService = service;
    }
    selectedShop = name;
    document.getElementById("shopName").innerText = name;
    document.getElementById("bookingModal").style.display = "flex";
}
function quickBook(service) {
    const label = service === "pet sitter" ? "Direct Booking - Pet Sitter" : "Direct Booking - Pet Boarding";
    openBooking(label, service);
}
function closeModal() {
    document.getElementById("bookingModal").style.display = "none";
}

function showBookingConfirmed(serviceName, date, time) {
    const message = document.getElementById("sparkle");
    message.innerHTML = `Booking Confirmed<br><span>${escapeHtml(serviceName)} on ${escapeHtml(date)} at ${escapeHtml(formatBookingTime(time))}</span>`;
    message.style.display = "block";
    setTimeout(() => {
        message.style.display = "none";
    }, 2200);
}

function submitBooking(e) {
    e.preventDefault();
    let form = e.target;
    let name = form.name.value;
    let date = form.date.value;
    let time = form.time.value;
    const serviceKey = normalizeServiceKey(selectedService);
    let key = date + "_" + serviceKey + "_" + time;
    if (!serviceKey) {
        alert("Please choose Pet Sitter or Pet Boarding first.");
        return;
    }
    if (bookings[key]) {
        alert("Already booked for this slot");
        return;
    }

    const submitButton = form.querySelector("button[type='submit']");
    submitButton.disabled = true;
    submitButton.innerText = "Confirming...";

    fetch("pet_booking.php", {
        method: "POST",
        headers: { "Content-Type": "application/x-www-form-urlencoded" },
        body: `name=${encodeURIComponent(name)}&service=${encodeURIComponent(selectedService)}&date=${encodeURIComponent(date)}&time=${encodeURIComponent(time)}`
    })
    .then(res => res.text())
    .then(data => {
        if (data.trim() === "success") {
            bookings[key] = true;
            addBookingToCalendar(serviceKey, date, time);
            const calendarId = serviceKey === "pet sitter" ? "calendar-home" : "calendar-boarding";
            calendarState[calendarId].date = new Date(date + "T00:00:00");
            renderCalendar(calendarId);
            form.reset();
            closeModal();
            showBookingConfirmed(serviceLabel(serviceKey), date, time);
        } else if (data.trim() === "already") {
            alert("Already booked for this slot.");
        } else if (data.trim() === "busy") {
            alert("Provider is busy on this date. Please choose another date.");
        } else {
            alert(data);
        }
    })
    .finally(() => {
        submitButton.disabled = false;
        submitButton.innerText = "Confirm Booking";
    });
}
/* CALENDAR */
const calendarState = {
    "calendar-home": { service: "pet sitter", date: getInitialCalendarDate("pet sitter") },
    "calendar-boarding": { service: "pet boarding", date: getInitialCalendarDate("pet boarding") }
};

function formatDateKey(year, month, day) {
    return `${year}-${String(month + 1).padStart(2, "0")}-${String(day).padStart(2, "0")}`;
}

function changePetCareMonth(id, direction) {
    calendarState[id].date.setMonth(calendarState[id].date.getMonth() + direction);
    renderCalendar(id);
}

function renderCalendar(id) {
    const cal = document.getElementById(id);
    const state = calendarState[id];
    const viewDate = state.date;
    const year = viewDate.getFullYear();
    const month = viewDate.getMonth();
    const days = new Date(year, month + 1, 0).getDate();
    const firstDay = new Date(year, month, 1).getDay();
    const serviceBookings = calendarBookings[state.service] || {};

    cal.innerHTML = `
        <div class="calendar-header">
            <button type="button" onclick="changePetCareMonth('${id}', -1)">&lt;</button>
            <span>${viewDate.toLocaleString("default", { month: "long", year: "numeric" })}</span>
            <button type="button" onclick="changePetCareMonth('${id}', 1)">&gt;</button>
        </div>
        <div class="calendar-weekdays">
            <span>Sun</span><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span>
        </div>
        <div class="calendar-days"></div>
    `;

    const daysGrid = cal.querySelector(".calendar-days");
    for (let i = 0; i < firstDay; i++) {
        daysGrid.appendChild(document.createElement("div"));
    }

    for (let i = 1; i <= days; i++) {
        const dateKey = formatDateKey(year, month, i);
        const times = serviceBookings[dateKey] || [];
        let d = document.createElement("div");
        d.className = "day";
        d.innerHTML = `<span class="date-number">${i}</span>`;
        if (times.length) {
            d.classList.add("booked");
            d.title = `${times.length} booking(s): ${times.join(", ")}`;
            d.innerHTML += `<span class="booking-times">${times.map(escapeHtml).join("<br>")}</span>`;
        }
        daysGrid.appendChild(d);
    }
}
renderCalendar("calendar-home");
renderCalendar("calendar-boarding");
window.addEventListener("load", refreshMapLayout);
window.addEventListener("resize", refreshMapLayout);
</script>
<style>
.container{background:#fff6ec;padding:40px;}
.title{text-align:center;font-size:30px;margin-bottom:20px;}
.search-box{text-align:center;margin-bottom:20px;}
.search-box input{padding:10px;width:250px;border-radius:8px;border:1px solid #ccc;}
.search-box button{padding:10px 15px;background:#2980b9;color:white;border:none;border-radius:8px;cursor:pointer;}
.map-status{text-align:center;margin:-8px 0 18px;color:#555;font-weight:700;}
.main-layout{display:flex;gap:30px;align-items:flex-start;}
#map{width:65%;height:500px;border-radius:15px;position:relative;z-index:1;overflow:hidden;}
.services{width:35%;display:flex;flex-direction:column;gap:20px;}
.service-card{background:white;padding:20px;border-radius:15px;box-shadow:0 5px 15px rgba(0,0,0,0.2);}
.btn-home{background:#2980b9;color:white;padding:10px;border:none;border-radius:8px;margin-top:10px;cursor:pointer;}
.btn-board{background:#3498db;color:white;padding:10px;border:none;border-radius:8px;margin-top:10px;cursor:pointer;}
.btn-book{background:#16a34a;color:white;padding:10px;border:none;border-radius:8px;margin-top:10px;cursor:pointer;}
.mini-calendar{margin-top:10px;}
.calendar-header{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:10px;font-weight:800;color:#1f2937;}
.calendar-header button{width:32px;height:32px;border:none;border-radius:8px;background:#e0f2fe;color:#075985;font-weight:900;cursor:pointer;}
.calendar-header button:hover{background:#bae6fd;}
.calendar-weekdays,.calendar-days{display:grid;grid-template-columns:repeat(7,1fr);gap:5px;}
.calendar-weekdays span{text-align:center;font-size:11px;font-weight:800;color:#64748b;}
.calendar-days{margin-top:6px;}
.day{background:#eee;padding:6px 4px;border-radius:8px;text-align:center;min-height:42px;font-weight:700;display:flex;flex-direction:column;justify-content:center;gap:2px;}
.date-number{line-height:16px;}
.booking-times{font-size:10px;line-height:12px;font-weight:800;word-break:break-word;}
.day.booked{background:#16a34a;color:white;box-shadow:0 0 0 2px rgba(22,163,74,0.18);}
.modal{display:none;position:fixed;inset:0;background:rgba(0,0,0,0.6);justify-content:center;align-items:center;z-index:10000;}
.modal-content{background:white;padding:30px;border-radius:15px;width:350px;position:relative;z-index:10001;box-shadow:0 15px 40px rgba(0,0,0,0.35);}
.modal-content input{width:100%;padding:10px;margin:10px 0;}
.close{cursor:pointer;font-size:20px;float:right;}
.user-location-tag{color:#d90429;font-weight:700;}
.pet-location-tag{color:#1d4ed8;font-weight:700;}
#sparkle{display:none;position:fixed;top:40%;left:50%;transform:translate(-50%,-50%);z-index:10002;font-size:32px;background:white;padding:25px;border-radius:15px;box-shadow:0 10px 30px rgba(0,0,0,0.3);animation:sparkle 1s infinite alternate;}
#sparkle span{display:block;margin-top:8px;font-size:16px;color:#166534;font-weight:800;}
@keyframes sparkle{from{transform:translate(-50%,-50%) scale(1);}to{transform:translate(-50%,-50%) scale(1.1);}}
</style>
<?php include 'footer.php'; ?>
