// StockTool: native, read-only MT5 bridge for the Data Manager web button.
// One attached Expert Advisor handles the existing Data Manager universe.
// No orders, trading permissions, DLL imports, Python or Windows agent required.
#property strict
#property version "2.00"
#property description "Receives the StockTool web update request inside MT5. Read-only."

input string InpApiURL = "https://www.stocktool.eu/test/data-manager/api/ingest.php";
input string InpApiKey = "";
input int InpInitialBars = 300;
input int InpPollSeconds = 10;
input int InpMaxCatchupBars = 20000;

struct WorkItem {
   string symbol;
   string frame;
   ENUM_TIMEFRAMES period;
   datetime last;
};
WorkItem g_plan[];
MqlRates g_rates[];
string g_base = "", g_job = "", g_resume = "", g_message = "";
string g_brokerNames[], g_upperNames[];
string g_jobFile = "", g_lockFile = "";
long g_account = 0;
int g_lock = INVALID_HANDLE, g_position = 0, g_offset = 0;
int g_errors = 0, g_attempts = 0, g_http = 0;
bool g_loading = false, g_finishing = false, g_finishOk = false;
datetime g_nextPoll = 0, g_nextHeartbeat = 0, g_retryAt = 0;

bool ValidSymbol(const string symbol) {
   int n = StringLen(symbol);
   if(n < 1 || n > 30) return false;
   for(int i=0; i<n; i++) {
      ushort c=StringGetCharacter(symbol,i);
      if(!((c>=65&&c<=90)||(c>=48&&c<=57)||c==46||c==95||c==45||c==58)) return false;
   }
   return true;
}
bool ValidJob(const string id) {
   if(StringLen(id)!=32) return false;
   for(int i=0;i<32;i++) {
      ushort c=StringGetCharacter(id,i);
      if(!((c>=48&&c<=57)||(c>=97&&c<=102))) return false;
   }
   return true;
}
ENUM_TIMEFRAMES Period(const string name) {
   if(name=="H1") return PERIOD_H1;
   if(name=="H4") return PERIOD_H4;
   if(name=="D1") return PERIOD_D1;
   if(name=="W1") return PERIOD_W1;
   return PERIOD_CURRENT;
}
bool Http(const string method,const string endpoint,const string body,string &reply) {
   char post[], response[];
   string headers="X-StockTool-Key: "+InpApiKey+"\r\nContent-Type: application/json\r\n";
   string responseHeaders;
   int bytes=StringToCharArray(body,post,0,WHOLE_ARRAY,CP_UTF8);
   if(bytes>0) ArrayResize(post,bytes-1);
   ResetLastError();
   g_http=WebRequest(method,g_base+endpoint,headers,12000,post,response,responseHeaders);
   if(g_http!=200) {
      Print("StockTool: HTTP ",g_http," / MT5 error ",GetLastError(),". Request not confirmed.");
      if(g_http==-1) Print("StockTool: allow https://www.stocktool.eu in Tools > Options > Expert Advisors > WebRequest.");
      return false;
   }
   if(ArraySize(response)>1048576) return false;
   reply=CharArrayToString(response,0,WHOLE_ARRAY,CP_UTF8);
   return true;
}
bool Control(const string action,const string extra="") {
   string reply;
   string body="{\"action\":\""+action+"\",\"id\":\""+g_job+"\""+extra+"}";
   return Http("POST","sync-control.php?client=mt5",body,reply) && StringFind(reply,"\"ok\":true")>=0;
}
void SaveJob(const string id) {
   int file=FileOpen(g_jobFile,FILE_WRITE|FILE_TXT|FILE_ANSI);
   if(file==INVALID_HANDLE) { Print("StockTool: cannot save restart marker."); return; }
   FileWriteString(file,id); FileClose(file);
}
void BeginFinish(const bool ok,const string message) {
   g_loading=false; g_finishing=true; g_finishOk=ok; g_message=message;
   g_nextPoll=0;
}
bool LoadPlan() {
   string reply;
   if(!Http("GET","datasets.php?format=mt5","",reply)) return false;
   StringReplace(reply,"\r","");
   string lines[];
   int count=StringSplit(reply,10,lines);
   if(count<2 || lines[0]!="STOCKTOOL_PLAN_V1" || count>4002) return false;
   ArrayResize(g_plan,0);
   string previous="";
   for(int i=1;i<count;i++) {
      if(lines[i]=="") continue;
      string fields[];
      if(StringSplit(lines[i],124,fields)!=3 || !ValidSymbol(fields[0]) || Period(fields[1])==PERIOD_CURRENT) return false;
      if(StringLen(fields[2])<1 || StringLen(fields[2])>11) return false;
      for(int j=0;j<StringLen(fields[2]);j++) {
         ushort c=StringGetCharacter(fields[2],j);
         if(c<48||c>57) return false;
      }
      long stamp=StringToInteger(fields[2]);
      if(stamp<0 || stamp>(long)TimeGMT()+86400) return false;
      string identity=fields[0]+"|"+fields[1];
      if(identity==previous) return false;
      previous=identity;
      int n=ArraySize(g_plan); ArrayResize(g_plan,n+1);
      g_plan[n].symbol=fields[0]; g_plan[n].frame=fields[1];
      g_plan[n].period=Period(fields[1]); g_plan[n].last=(datetime)stamp;
   }
   if(ArraySize(g_plan)<1) return false;
   int total=SymbolsTotal(false);
   ArrayResize(g_brokerNames,total); ArrayResize(g_upperNames,total);
   for(int i=0;i<total;i++) {
      g_brokerNames[i]=SymbolName(i,false);
      g_upperNames[i]=g_brokerNames[i]; StringToUpper(g_upperNames[i]);
   }
   g_position=0;g_offset=0;g_errors=0;g_attempts=0;
   ArrayResize(g_rates,0);
   return true;
}
string BrokerSymbol(const string stored) {
   for(int i=0;i<ArraySize(g_brokerNames);i++) if(g_brokerNames[i]==stored) return stored;
   string found="";
   for(int i=0;i<ArraySize(g_upperNames);i++) {
      if(g_upperNames[i]!=stored) continue;
      if(found!="") return ""; // Case-colliding symbols are ambiguous; never guess.
      found=g_brokerNames[i];
   }
   return found;
}
string BarJson(MqlRates &bar,const int digits) {
   return "{\"t\":"+IntegerToString((long)bar.time)+
      ",\"o\":"+DoubleToString(bar.open,digits)+",\"h\":"+DoubleToString(bar.high,digits)+
      ",\"l\":"+DoubleToString(bar.low,digits)+",\"c\":"+DoubleToString(bar.close,digits)+
      ",\"v\":"+IntegerToString(bar.tick_volume)+"}";
}
void Advance(const bool failed=false) {
   if(failed) g_errors++;
   g_position++;g_offset=0;g_attempts=0;g_retryAt=0;
   ArrayResize(g_rates,0);
   Comment("StockTool: ",g_position," / ",ArraySize(g_plan)," datasets; errors: ",g_errors);
   if(g_position>=ArraySize(g_plan))
      BeginFinish(g_errors==0,g_errors==0 ? "MT5: kontrola a prenos dat dokonceny." :
                  "MT5: cast dat se nepodarilo prenest. Podrobnosti jsou v zalozce Experti.");
}
void RetryDataset(const string message) {
   g_attempts++;
   if(g_attempts<6) {g_retryAt=TimeLocal()+5;return;}
   Print("StockTool: ",g_plan[g_position].symbol," ",g_plan[g_position].frame," - ",message);
   Advance(true);
}
void DatasetStep() {
   if(TimeLocal()<g_retryAt) return;
   string symbol=BrokerSymbol(g_plan[g_position].symbol);
   if(symbol=="" || !SymbolSelect(symbol,true)) {
      Print("StockTool: broker does not provide an unambiguous ",g_plan[g_position].symbol);
      Advance(true); return;
   }
   ENUM_TIMEFRAMES period=g_plan[g_position].period;
   // Match the existing Python bridge: at a weekend/market closure, bar zero
   // can already be completed even though no next tick has opened a new bar.
   datetime latestOpen=iTime(symbol,period,0);
   if(latestOpen==0) {RetryDataset("MT5 history unavailable");return;}
   int newestPosition=((long)latestOpen+PeriodSeconds(period)<=(long)TimeGMT()-5)?0:1;
   datetime lastClosed=iTime(symbol,period,newestPosition);
   if(lastClosed==0) {RetryDataset("MT5 history unavailable");return;}
   datetime stored=g_plan[g_position].last;
   if(stored>lastClosed) {
      Print("StockTool: stored history is ahead of this MT5 terminal: ",symbol," ",g_plan[g_position].frame);
      Advance(true);return;
   }
   if(stored==lastClosed) {Advance();return;}
   if(ArraySize(g_rates)==0) {
      int copied;
      ArraySetAsSeries(g_rates,false);
      if(stored==0) copied=CopyRates(symbol,period,newestPosition,InpInitialBars,g_rates);
      else copied=CopyRates(symbol,period,stored,lastClosed,g_rates);
      if(copied<1 || !SeriesInfoInteger(symbol,period,SERIES_SYNCHRONIZED)) {
         ArrayResize(g_rates,0);RetryDataset("history download incomplete");return;
      }
      if(copied>InpMaxCatchupBars) {
         Print("StockTool: catch-up exceeds configured limit for ",symbol);
         Advance(true);return;
      }
      if(g_rates[copied-1].time!=lastClosed) {
         ArrayResize(g_rates,0);RetryDataset("latest closed candle missing");return;
      }
      if(stored>0 && g_rates[0].time!=stored) {
         ArrayResize(g_rates,0);RetryDataset("broker history does not reach the saved checkpoint");return;
      }
   }
   int digits=(int)SymbolInfoInteger(symbol,SYMBOL_DIGITS);
   digits=(int)MathMax(0,MathMin(10,digits));
   int count=(int)MathMin(300,ArraySize(g_rates)-g_offset);
   string json="{\"symbol\":\""+g_plan[g_position].symbol+"\",\"timeframe\":\""+
               g_plan[g_position].frame+"\",\"bars\":[";
   for(int i=0;i<count;i++) {
      if(i>0) json+=",";
      json+=BarJson(g_rates[g_offset+i],digits);
   }
   json+="]}";
   string reply;
   if(!Http("POST","ingest.php",json,reply) || StringFind(reply,"\"ok\":true")<0) {
      if(g_http==401||g_http==403) {
         BeginFinish(false,"MT5: API klic nebyl prijat serverem.");return;
      }
      RetryDataset("upload not confirmed");return;
   }
   g_attempts=0;g_offset+=count;
   if(g_offset>=ArraySize(g_rates)) Advance();
}
void Poll() {
   string reply;
   string endpoint="sync-control.php?worker=poll&client=mt5&format=mt5";
   if(ValidJob(g_resume)) endpoint+="&resume="+g_resume;
   g_nextPoll=TimeLocal()+InpPollSeconds;
   if(!Http("GET",endpoint,"",reply)) return;
   StringReplace(reply,"\r","");
   string lines[];
   if(StringSplit(reply,10,lines)<2 || lines[0]!="STOCKTOOL_CONTROL_V1" || StringFind(lines[1],"JOB=")!=0) return;
   string job=StringSubstr(lines[1],4);
   if(!ValidJob(job)) {
      // The old request may already have expired or completed before restart.
      if(ValidJob(g_resume)) {g_resume="";FileDelete(g_jobFile);}
      return;
   }
   g_job=job;g_resume=job;SaveJob(job);g_loading=true;g_nextHeartbeat=0;g_attempts=0;
   Print("StockTool: web update request accepted inside MT5.");
}
int OnInit() {
   string suffix="ingest.php";
   if(StringFind(InpApiURL,"https://")!=0 || StringLen(InpApiURL)<StringLen(suffix) ||
      StringSubstr(InpApiURL,StringLen(InpApiURL)-StringLen(suffix))!=suffix ||
      StringLen(InpApiKey)<32 || InpInitialBars<1 || InpInitialBars>5000 ||
      InpPollSeconds<5 || InpPollSeconds>60 || InpMaxCatchupBars<5000 || InpMaxCatchupBars>20000)
      return INIT_PARAMETERS_INCORRECT;
   for(int i=0;i<StringLen(InpApiKey);i++) {
      ushort c=StringGetCharacter(InpApiKey,i);
      if(c<32 || c>126) return INIT_PARAMETERS_INCORRECT;
   }
   g_base=StringSubstr(InpApiURL,0,StringLen(InpApiURL)-StringLen(suffix));
   g_account=AccountInfoInteger(ACCOUNT_LOGIN);
   g_jobFile="StockToolBridge_"+IntegerToString(g_account)+".job";
   g_lockFile="StockToolBridge.lock";
   g_lock=FileOpen(g_lockFile,FILE_READ|FILE_WRITE|FILE_BIN);
   if(g_lock==INVALID_HANDLE) {Print("StockTool: another bridge is already attached in this terminal.");return INIT_FAILED;}
   int file=FileOpen(g_jobFile,FILE_READ|FILE_TXT|FILE_ANSI);
   if(file!=INVALID_HANDLE) {g_resume=FileReadString(file);FileClose(file);}
   if(!EventSetTimer(1)) {FileClose(g_lock);g_lock=INVALID_HANDLE;return INIT_FAILED;}
   Print("StockTool: ready for the web button. No standalone Python process required.");
   Comment("StockTool: ceka na tlacitko Aktualizovat data z MT5.");
   return INIT_SUCCEEDED;
}
void OnTimer() {
   if(!TerminalInfoInteger(TERMINAL_CONNECTED)) return;
   if(AccountInfoInteger(ACCOUNT_LOGIN)!=g_account) {
      Print("StockTool: account changed; reattach bridge before uploading any data.");
      EventKillTimer();return;
   }
   if(g_job=="") {if(TimeLocal()>=g_nextPoll) Poll();return;}
   if(g_finishing) {
      if(TimeLocal()<g_nextPoll) return;
      string extra=",\"success\":"+(g_finishOk?"true":"false")+",\"message\":\""+g_message+"\"";
      if(Control("finish",extra)) {
         Print("StockTool: ",g_message);
         g_job="";g_resume="";g_finishing=false;FileDelete(g_jobFile);
         g_nextPoll=TimeLocal()+InpPollSeconds;
         Comment("StockTool: ",g_message," Ceka na dalsi pozadavek.");
      }else if(g_http==409) {
         g_job="";g_resume="";g_finishing=false;FileDelete(g_jobFile);
      }else g_nextPoll=TimeLocal()+InpPollSeconds;
      return;
   }
   if(TimeLocal()>=g_nextHeartbeat) {
      string extra=",\"progress\":"+IntegerToString(g_position)+",\"total\":"+IntegerToString(ArraySize(g_plan));
      bool valid=Control("heartbeat",extra);g_nextHeartbeat=TimeLocal()+20;
      if(!valid) {
         if(g_http==409) {
            Print("StockTool: request no longer active; upload stopped.");
            g_job="";g_resume="";g_loading=false;FileDelete(g_jobFile);
            g_nextPoll=TimeLocal()+InpPollSeconds;
         }
         return;
      }
   }
   if(g_loading) {
      if(TimeLocal()<g_retryAt) return;
      if(LoadPlan()) {g_loading=false;g_attempts=0;g_nextHeartbeat=0;}
      else {g_attempts++;g_retryAt=TimeLocal()+10;if(g_attempts>=3) BeginFinish(false,"MT5: seznam akcii se nepodarilo nacist.");}
      return;
   }
   // Bound each timer callback; never place an order or evaluate a trading signal.
   for(int i=0;i<4 && !g_finishing;i++) DatasetStep();
}
void OnDeinit(const int reason) {
   EventKillTimer();
   if(g_lock!=INVALID_HANDLE) FileClose(g_lock);
   Comment("");
   // The saved job marker allows the same request to resume after restarting MT5.
}
