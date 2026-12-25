/* Admin dashboard interactions. PHP data is injected through window.adminDashboardData in dashboard.php. */
const dashboardData = window.adminDashboardData || {};
const subscriptionRecords = dashboardData.subscriptionRecords || [];
const revenueRecords = dashboardData.revenueRecords || [];
const revenueNotice = dashboardData.revenueNotice || '';
    const monthNames = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    const monthSelect = document.getElementById('analyticsMonth');
    monthNames.forEach((name, index) => monthSelect.add(new Option(name, String(index+1))));
    monthSelect.value = String(window.adminDashboardData?.currentMonth || new Date().getMonth() + 1);
    const money = n => 'RM ' + n.toLocaleString('en-MY',{minimumFractionDigits:2,maximumFractionDigits:2});
    const graph = new Chart(document.getElementById('subscriptionChart'), {
        type:'bar', data:{labels:[],datasets:[]},
        options:{responsive:true,maintainAspectRatio:false,interaction:{mode:'index',intersect:false},
            plugins:{legend:{position:'bottom',labels:{font:{family:'Urbanist',weight:'600'}}}},
            scales:{y:{beginAtZero:true,ticks:{precision:0}},x:{ticks:{maxRotation:45,minRotation:0}}}}
    });
    function setPeriod(period){
        document.getElementById('periodType').value=period;
        document.querySelectorAll('.period-tab').forEach(b=>{
            b.classList.toggle('active',b.dataset.period===period);
            b.setAttribute('aria-pressed',String(b.dataset.period===period));
        });
        document.getElementById('monthControl').hidden=period==='yearly';
        renderAnalytics();
    }
    function renderAnalytics(){
        const period=document.getElementById('periodType').value;
        const year=Number(document.getElementById('analyticsYear').value);
        const month=Number(monthSelect.value);
        const planKeys=['monthly','3 months','yearly'];
        const planLabels=['1 Month','3 Months','1 Year'];
        const categories=['General','Student'];
        const colors={General:'#b8860b',Student:'#3478b8'};
        const periodRecords=subscriptionRecords.filter(r=>{
            const parts=r.date.split('-').map(Number);
            return parts[0]===year && (period==='yearly'||parts[1]===month);
        });
        graph.data.labels=planLabels;
        graph.data.datasets=categories.map(category=>({
            label:category,
            data:planKeys.map(plan=>periodRecords.reduce((sum,r)=>sum+(r.plan===plan && r.category===category ? Number(r.count):0),0)),
            backgroundColor:colors[category],borderRadius:5,maxBarThickness:75
        }));
        graph.update();
        const label=period==='yearly'?String(year):`${monthNames[month-1]} ${year}`;
        document.getElementById('analyticsChartTitle').textContent=`Student vs General subscriptions — ${label}`;
        const total=graph.data.datasets.reduce((sum,d)=>sum+d.data.reduce((a,b)=>a+b,0),0);
        const general=graph.data.datasets[0].data.reduce((a,b)=>a+b,0);
        const student=graph.data.datasets[1].data.reduce((a,b)=>a+b,0);
        document.getElementById('analyticsSummary').textContent=`${label} · ${total} subscriptions · General: ${general} · Student: ${student}`;
    }
    function renderRevenue(){
        const selectedYear=Number(document.getElementById('revenueYear').value);
        const totals={'monthly':0,'3 months':0,'yearly':0,'walk-in':0};
        revenueRecords.forEach(r=>{
            const recordYear=Number(String(r.date).slice(0,4));
            if(recordYear===selectedYear && Object.hasOwn(totals,r.plan)) totals[r.plan]+=Number(r.amount);
        });
        document.getElementById('revenueTotals').innerHTML=[['monthly','1 Month'],['3 months','3 Months'],['yearly','1 Year'],['walk-in','Walk-in']].map(([key,label])=>`<div class="analytics-total"><span>${label}</span><strong>${money(totals[key])}</strong></div>`).join('');
        const memberTotal=totals.monthly+totals['3 months']+totals.yearly;
        const total=memberTotal+totals['walk-in'];
        document.getElementById('revenueSummary').textContent=`${selectedYear} · Member income: ${money(memberTotal)} · Walk-in income: ${money(totals['walk-in'])} · Total revenue: ${money(total)}`;
    }
    const revenueNoticeElement=document.getElementById('revenueNotice');
    revenueNoticeElement.hidden=!revenueNotice;
    revenueNoticeElement.textContent=revenueNotice;
    renderRevenue();
    setPeriod('yearly');

    // JAVASCRIPT LIVE FILTER LOGIC
    function filterTable() {
        const searchInput = document.getElementById('searchInput').value.toLowerCase();
        const planFilter = document.getElementById('planFilter').value;
        const yearFilter = document.getElementById('yearFilter').value;
        const tableRows = document.querySelectorAll('#membersTable tbody tr');

        tableRows.forEach(row => {
            const rowId = (row.getAttribute('data-id') || '').toLowerCase();
            const rowPlan = row.getAttribute('data-plan');
            const rowYear = row.getAttribute('data-year');
            const rowText = row.textContent.toLowerCase();

            const matchesSearch = rowText.includes(searchInput) || rowId.includes(searchInput);
            const matchesPlan = (planFilter === 'all' || rowPlan === planFilter);
            const matchesYear = (yearFilter === 'all' || rowYear === yearFilter);

            // Mark the match; pagination then shows 10 matching rows per page.
            row.dataset.match = (matchesSearch && matchesPlan && matchesYear) ? '1' : '0';
        });
        window.AdminPagination?.refresh('#membersTable', { reset: true });
    }
